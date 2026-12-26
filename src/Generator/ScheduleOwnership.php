<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Generator;

use DateInterval;
use DateTimeImmutable;
use Psr\SimpleCache\CacheInterface;
use Yiisoft\Scheduler\Exception\LockTimeoutException;
use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\Exception\RuntimeException;
use Yiisoft\Scheduler\Lock\LockInterface;

use function array_map;
use function hash;
use function implode;
use function intdiv;
use function max;
use function is_array;
use function is_string;
use function preg_replace;
use function sprintf;
use function strlen;
use function strtolower;
use function trim;

/**
 * Which process plans one schedule, and which tasks it took the schedule on with.
 *
 * The schedule lock keeps two processes out of one tick. This is the longer contract above it:
 * one process plans a schedule from the moment it starts until it stops, and a second process
 * started against the same schedule plans nothing at all rather than taking every other tick.
 *
 * Ownership is kept per schedule, found by the name with the differences a retyped name picks
 * up taken out, so two spellings of one name are one schedule rather than two owners of the
 * same records. What the owner took it on with is kept beside it as a revision, which is the
 * one the application gave the schedule or else its tasks and policies: a process whose
 * revision has changed under it is fenced, because what it planned was worked out from a
 * schedule that is no longer the one the records belong to.
 *
 * An owner that stops releases it. One that is killed leaves the record behind, and the next
 * process takes over as soon as it can prove that process is gone. An owner it can see is still
 * there keeps the schedule, and one it cannot ask about is replaced once the replacement window
 * has run out. Ownership of a schedule is not ownership of a run: taking
 * a schedule over says nothing about the tasks a dead owner had started, which stay claimed
 * until the checkpoint hands them back.
 *
 * This is a contract between the processes reading one state, and the schedule lock is what
 * makes it exclusive: the read and the write that settle an owner are made with the lock held,
 * and so is every step that depends on the answer, see {@see whileLocked()}. A state is
 * therefore not taken without a lock. {@see TaskGenerator} gives a schedule that has a state
 * and no lock of its own one that holds between the processes of one host. Proving that a
 * process of another host is gone is not something this can do, so a window is what bounds the
 * wait there. None of this makes it failover between servers, which is a decision of its own.
 *
 * @internal
 *
 * @phpstan-type Record = array{owner: string, revision: string, since: string, seen: string}
 */
final class ScheduleOwnership
{
    private const CACHE_KEY_PREFIX = 'yii_schedule_owner_';

    /**
     * How long to wait for the schedule lock before giving up on taking the schedule over.
     * The same bound the checkpoint writes under, for the same reason: long enough to outlast
     * another process's read and write, short enough not to wait on a lock nobody will give up.
     */
    private const WRITE_LOCK_TIMEOUT_SECONDS = 10;

    /**
     * The record this process wrote when it took the schedule on: the owner, the revision and
     * the moment it has held it since. Kept until the schedule is handed back, through being
     * fenced as well, so that what {@see release()} takes away is that record and no other.
     * The moment it was last written is kept beside them, for {@see renewAt()}.
     *
     * @var Record|null
     */
    private ?array $acquired = null;

    /** Whether the caller is holding the schedule lock, see {@see whileLocked()}. */
    private bool $locked = false;

    public function __construct(
        private readonly string $scheduleName,
        private readonly ?CacheInterface $state = null,
        private readonly ?LockInterface $lock = null,
    ) {
        // Refused rather than run without one: PSR-16 cannot be asked to write a value only
        // where it still holds the one that was read, so without a lock two processes starting
        // at the same moment would both find the schedule free and both take it.
        if (null !== $state && null === $lock) {
            throw new LogicException(sprintf(
                'Which process is planning schedule "%s" cannot be kept in a state without a lock.',
                $scheduleName,
            ));
        }
    }

    /**
     * Runs an operation for a caller that is already holding the schedule lock, so that what
     * is asked of the ownership inside it does not take the lock a second time: a lock is not
     * reentrant. This is how the answer to who is planning and the write that depends on it
     * are made one step, with no moment between them for the schedule to change hands in.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function whileLocked(callable $operation): mixed
    {
        $locked = $this->locked;
        $this->locked = true;

        try {
            return $operation();
        } finally {
            $this->locked = $locked;
        }
    }

    /**
     * Takes the schedule on, or says who has it.
     *
     * @param string $revision What the tasks of the schedule are, as {@see revisionOf()} writes
     * them down.
     * @param DateInterval $replaceAfter How long an owner that has not been heard from is left
     * before another process may replace it.
     */
    public function acquire(string $revision, DateTimeImmutable $now, DateInterval $replaceAfter): OwnershipStatus
    {
        // A schedule with no state has nowhere to keep an owner, and nothing a second process
        // could read if it had one. Its lock is the whole of its coordination.
        if (null === $this->state) {
            $this->acquired = [
                'owner' => ProcessOwner::current(),
                'revision' => $revision,
                'since' => self::stamp($now),
                'seen' => self::stamp($now),
            ];

            return OwnershipStatus::Held;
        }

        return $this->exclusively(function () use ($revision, $now, $replaceAfter): OwnershipStatus {
            $record = $this->read();
            $me = ProcessOwner::current();

            if (null !== $record && $record['owner'] !== $me && !self::isReplaceable($record, $now, $replaceAfter)) {
                return OwnershipStatus::Taken;
            }

            // A record of this process with other tasks in it is the planner before this one,
            // which the process outlived: taking the schedule over is what starting is, and a
            // second owner is not what a changed configuration makes.
            $continuing = null !== $record && $record['owner'] === $me && $record['revision'] === $revision;

            // Carrying on where this process left off, recently enough that the record already
            // says so. A process driven a tick at a time writes nothing to start a tick.
            if ($continuing && !self::isStale($record, $now, $replaceAfter)) {
                $this->acquired = $record;

                return OwnershipStatus::Held;
            }

            return $this->takeOver($revision, $now, $continuing ? $record['since'] : self::stamp($now));
        });
    }

    /**
     * Says this process is still there, and answers whether the schedule is still its to plan.
     */
    public function keep(string $revision, DateTimeImmutable $now, DateInterval $replaceAfter): OwnershipStatus
    {
        $changed = null !== $this->acquired && $this->acquired['revision'] !== $revision;

        if (null === $this->state) {
            return $changed ? OwnershipStatus::Fenced : OwnershipStatus::Held;
        }

        // What was acquired is kept: the record in the state may still be the one this process
        // wrote, and release() is what takes it away.
        if ($changed) {
            return OwnershipStatus::Fenced;
        }

        return $this->exclusively(function () use ($revision, $now, $replaceAfter): OwnershipStatus {
            $record = $this->read();
            $me = ProcessOwner::current();

            // Taken over by a process planning other tasks, or holding other tasks itself:
            // either way the schedule this process took on is not the one the records belong
            // to now, and nothing worked out from it may be handed out.
            if (null !== $record && $record['revision'] !== $revision) {
                return OwnershipStatus::Fenced;
            }

            // Gone, or another process's with the same tasks: this one may take it back where
            // that process is gone too, and plans nothing while it is not.
            if (null === $record || $record['owner'] !== $me) {
                $this->acquired = null;

                return $this->acquireUnderLock($revision, $now, $replaceAfter, $record);
            }

            // Written down again only once the window is half spent. A tick is not news, and a
            // record rewritten every tick is a write per tick of every schedule that has one;
            // what the window has to be told is that this process was here recently enough.
            if (self::isStale($record, $now, $replaceAfter)) {
                $record['seen'] = self::stamp($now);
                $this->write($record);
            }

            if (null !== $this->acquired) {
                $this->acquired['seen'] = $record['seen'];
            }

            return OwnershipStatus::Held;
        });
    }

    /**
     * Hands the schedule back, where the record is still the one this process wrote.
     */
    public function release(): void
    {
        $acquired = $this->acquired;

        // Nothing of this process's to hand back: it never took the schedule on.
        if (null === $acquired) {
            return;
        }

        $this->acquired = null;

        if (null === $this->state) {
            return;
        }

        $this->exclusively(function () use ($acquired): bool {
            $record = $this->read();

            // The record of a replacement differs in at least one of the three, whether it is
            // another process or another planner of this one, and is left where it is. A
            // forked child is not the process that wrote it either.
            $mine = null !== $record
                && $record['owner'] === ProcessOwner::current()
                && $record['owner'] === $acquired['owner']
                && $record['revision'] === $acquired['revision']
                && $record['since'] === $acquired['since'];

            if ($mine) {
                $this->delete();
            }

            return $mine;
        });
    }

    /**
     * When this process has to be heard from again, while it holds a schedule with a state:
     * the moment {@see keep()} next writes the record, half the window after it last did. A
     * planner with nothing due until later than that is woken for it, because a process that
     * cannot ask whether this one is still there has only the record to go by.
     */
    public function renewAt(DateInterval $replaceAfter): ?DateTimeImmutable
    {
        if (null === $this->state || null === $this->acquired) {
            return null;
        }

        $seen = DateTimeImmutable::createFromFormat('U.u', $this->acquired['seen']);

        if (!$seen instanceof DateTimeImmutable) {
            return null;
        }

        return $seen->modify(sprintf('+%d seconds', self::renewAfterSeconds($replaceAfter)));
    }

    /** Who the record says is planning the schedule, for a process that is not. */
    public function holder(): ?string
    {
        if (null === $this->state) {
            return null;
        }

        return $this->read()['owner'] ?? null;
    }

    /**
     * What a schedule is taken on with, as one string: the parts in the order they were given,
     * so two schedules of the same parts read the same and one that gained, lost or changed a
     * part does not. Which parts those are is {@see TaskGenerator}'s to say.
     *
     * @param list<string> $parts
     */
    public static function revisionOf(array $parts): string
    {
        // Each part with its length before it, so that a part holding a line break cannot read
        // as the end of one part and the start of the next.
        return hash('xxh3', implode("\n", array_map(
            static fn(string $part): string => strlen($part) . ':' . $part,
            $parts,
        )));
    }

    /**
     * The schedule a name stands for. A name that was retyped picks up surrounding space, a
     * doubled space and a changed case; none of those is a second schedule, and reading them
     * as one keeps two processes off one set of records.
     */
    public static function canonical(string $name): string
    {
        return strtolower((string) preg_replace('/\s+/', ' ', trim($name)));
    }

    /**
     * Where the owner of a schedule is kept. Every spelling of one name answers with one key,
     * which is what keeps two spellings from being two owners.
     */
    public static function keyFor(string $scheduleName): string
    {
        return self::CACHE_KEY_PREFIX . hash('xxh3', self::canonical($scheduleName));
    }

    /**
     * The step of {@see acquire()} that runs with the lock already held, for a keep() that
     * found the schedule free again.
     *
     * @param Record|null $record
     */
    private function acquireUnderLock(
        string $revision,
        DateTimeImmutable $now,
        DateInterval $replaceAfter,
        ?array $record,
    ): OwnershipStatus {
        if (null !== $record && !self::isReplaceable($record, $now, $replaceAfter)) {
            return OwnershipStatus::Taken;
        }

        return $this->takeOver($revision, $now, self::stamp($now));
    }

    /**
     * Writes this process in as the owner and reads the record back.
     *
     * The schedule lock is held by now, so no other process is between its own read and write
     * of the record. Reading it back is for the state rather than for another process: a
     * state that did not keep what it was given must not leave this process planning.
     */
    private function takeOver(string $revision, DateTimeImmutable $now, string $since): OwnershipStatus
    {
        $me = ProcessOwner::current();
        $record = ['owner' => $me, 'revision' => $revision, 'since' => $since, 'seen' => self::stamp($now)];

        $this->write($record);

        $written = $this->read();

        if (null === $written || $written['owner'] !== $me) {
            $this->acquired = null;

            return OwnershipStatus::Taken;
        }

        $this->acquired = $record;

        return OwnershipStatus::Held;
    }

    /**
     * Whether the moment a record was last written is far enough behind to write it again: half
     * the window, so that a record is always fresher than the window it is read against.
     *
     * @param Record $record
     */
    private static function isStale(array $record, DateTimeImmutable $now, DateInterval $replaceAfter): bool
    {
        $seen = DateTimeImmutable::createFromFormat('U.u', $record['seen']);

        if (!$seen instanceof DateTimeImmutable) {
            return true;
        }

        return $now->getTimestamp() - $seen->getTimestamp() >= self::renewAfterSeconds($replaceAfter);
    }

    private static function renewAfterSeconds(DateInterval $replaceAfter): int
    {
        return max(1, intdiv(self::seconds($replaceAfter), 2));
    }

    /** A window as a whole number of seconds, which is what two moments can be compared by. */
    private static function seconds(DateInterval $window): int
    {
        $epoch = new DateTimeImmutable('@0');

        return $epoch->add($window)->getTimestamp();
    }

    /**
     * Whether the process named by a record may be replaced. One proved gone may be replaced at
     * once. One known to be there is not replaced however long ago it was heard from: a planner
     * with nothing due writes nothing while it sleeps, and replacing it would be two processes
     * planning one schedule. One that cannot be asked about is replaced once the window since
     * it was last heard from has run out.
     *
     * @param Record $record
     */
    private static function isReplaceable(array $record, DateTimeImmutable $now, DateInterval $replaceAfter): bool
    {
        if (ProcessOwner::isGone($record['owner'])) {
            return true;
        }

        if (ProcessOwner::isLive($record['owner'])) {
            return false;
        }

        $seen = DateTimeImmutable::createFromFormat('U.u', $record['seen']);

        // A record whose moment cannot be read says nothing about when its owner was last
        // there, which is the one case where the window cannot bound the wait.
        return !$seen instanceof DateTimeImmutable || $seen->add($replaceAfter) <= $now;
    }

    /**
     * @return Record|null
     */
    private function read(): ?array
    {
        if (null === $this->state) {
            return null;
        }

        /** @var mixed $stored */
        $stored = $this->state->get($this->key());

        if (!is_array($stored)) {
            return null;
        }

        foreach (['owner', 'revision', 'since', 'seen'] as $field) {
            if (!isset($stored[$field]) || !is_string($stored[$field])) {
                // Half a record names nobody, so it stands for nobody rather than for a process
                // that can never be replaced.
                return null;
            }
        }

        /** @var Record $stored */
        return $stored;
    }

    /**
     * @param Record $record
     */
    private function write(array $record): void
    {
        if (null === $this->state) {
            return;
        }

        if (!$this->state->set($this->key(), $record)) {
            throw new RuntimeException(sprintf(
                'Unable to write down which process is planning schedule "%s".',
                $this->scheduleName,
            ));
        }
    }

    private function delete(): void
    {
        $this->state?->delete($this->key());
    }

    private function key(): string
    {
        return self::keyFor($this->scheduleName);
    }

    private static function stamp(DateTimeImmutable $now): string
    {
        return $now->format('U.u');
    }

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    private function exclusively(callable $operation): mixed
    {
        if ($this->locked || null === $this->lock) {
            return $operation();
        }

        // Waiting rather than moving on, which is what a tick does: two processes starting at
        // once have to come away with one answer each about who is planning, and the one that
        // does not wait would read the schedule as free while the other is writing itself in.
        if (!$this->lock->acquire(self::WRITE_LOCK_TIMEOUT_SECONDS)) {
            throw new LockTimeoutException(sprintf(
                'Unable to settle which process is planning schedule "%s": the schedule lock was held'
                . ' for longer than %d seconds.',
                $this->scheduleName,
                self::WRITE_LOCK_TIMEOUT_SECONDS,
            ));
        }

        try {
            return $operation();
        } finally {
            $this->lock->release();
        }
    }
}
