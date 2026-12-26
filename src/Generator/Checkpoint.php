<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Generator;

use DateInterval;
use DateTimeImmutable;
use Psr\SimpleCache\CacheInterface;
use Throwable;
use Yiisoft\Scheduler\Lock\LockInterface;
use Yiisoft\Scheduler\Exception\LockTimeoutException;
use Yiisoft\Scheduler\Exception\RuntimeException;
use Yiisoft\Scheduler\TaskStatus;

use function array_key_last;
use function array_keys;
use function array_values;
use function count;
use function hash;
use function is_array;
use function is_string;
use function ksort;
use function sprintf;

/**
 * The persisted-or-not position of a schedule: which runs were already emitted.
 *
 * Each task keeps the time of its own last emitted run and what became of it; the schedule keeps
 * the time it was last evaluated to the end, which is where a task with no record starts. One
 * record per task keeps a stored value the same size however many tasks share a due time.
 *
 * A run is claimed as it is handed out and resolved once its outcome is known, so another process
 * reads a run in flight as taken and one that was never started can be given back.
 *
 * A claim carries the process that made it, and the run is handed out again once that process
 * is gone or the reclaim window runs out, whichever comes first. A process of another host, or
 * of a host without ext-posix, cannot be asked about, and a live one is no promise that the run
 * is still going either, since its pid may since have been given to something else. The window
 * is what bounds both, and asking about the process only brings it forward.
 *
 * A claim also carries the revision its task had when the run was claimed, as {@see
 * TaskGenerator} gives it. It is written once and kept through everything that is recorded
 * about the run afterwards. A run claimed under one revision is handed out again only under
 * that revision: a process whose task has another leaves the claim as it found it, because
 * what the run was admitted under is not what that process has, and running it under what is
 * configured now would be another run.
 *
 * @internal
 *
 * @phpstan-type Claim = array{string, DateTimeImmutable, string|null}
 * @phpstan-type Record = array{DateTimeImmutable, TaskStatus, string|null, DateTimeImmutable|null, array<string, Claim>}
 */
final class Checkpoint
{
    private const CACHE_KEY_PREFIX = 'yii_schedule_checkpoint_';

    /**
     * How long to wait for the schedule lock before giving up on recording what became of a run.
     * Long enough to outlast another process's read and write, short enough that a scheduler is
     * not held forever by a lock whose holder is gone.
     */
    private const WRITE_LOCK_TIMEOUT_SECONDS = 10;

    private ?DateTimeImmutable $time = null;
    /** @var array<string, Record> Run, outcome, and the owner, moment and claims of a task. */
    private array $records = [];
    /** @var array<string, true> Tasks whose record still carries an unresolved claim. */
    private array $claimedTasks = [];
    private bool $locked = false;
    private int $revision = 0;

    /** @var list<string> Ids of the tasks whose records are read back. */
    private array $taskIds = [];

    /** @var array<string, string> Task id to the revision its runs are claimed under. */
    private array $taskRevisions = [];

    /**
     * The name the keys are built from, as {@see ScheduleOwnership::canonical()} reads it: the
     * same one the owner of the schedule is kept under, so the process that takes a schedule
     * over reads the records of the one before it however either of them spelled the name.
     */
    private readonly string $canonicalName;

    public function __construct(
        private readonly string $scheduleName,
        private readonly ?CacheInterface $cache = null,
        private readonly ?LockInterface $lock = null,
    ) {
        $this->canonicalName = ScheduleOwnership::canonical($scheduleName);
    }

    /**
     * Acquires the schedule lock, if any. Returns false when another process holds it. The state
     * is re-read each time: another process may have advanced it while this one stood by.
     *
     * @param list<string> $taskIds Ids of the tasks of the schedule as it stands now, so a task
     *                              added after the scheduler was built has its record read back.
     * @param array<string, string> $taskRevisions Task id to the revision of the task. Its runs
     * are claimed under it, and a claim made under another is not handed out. A task without
     * one is claimed under none, and no claim of it is told from another.
     */
    public function acquire(array $taskIds, array $taskRevisions = []): bool
    {
        if (null !== $this->lock && !$this->lock->acquire(0)) {
            return false;
        }

        $this->taskIds = $taskIds;
        $this->taskRevisions = $taskRevisions;

        $this->locked = null !== $this->lock;

        // The caller only releases what it was told it acquired, so state that cannot be read
        // must not leave the lock behind.
        try {
            $this->load();
        } catch (Throwable $error) {
            $this->release();

            throw $error;
        }

        return true;
    }

    /** Changes when the state is replaced by one read back, so cached work can be recomputed. */
    public function revision(): int
    {
        return $this->revision;
    }

    /** Releases the lock, if held. The checkpoint itself is persisted as it is recorded. */
    public function release(): void
    {
        if ($this->locked) {
            $this->lock?->release();
            $this->locked = false;
        }
    }

    /** The time the schedule was last evaluated to the end: where a task with no record starts. */
    public function time(): ?DateTimeImmutable
    {
        return $this->time;
    }

    /**
     * @phpstan-return Record|null
     *
     * @return array{DateTimeImmutable, TaskStatus, string|null, DateTimeImmutable|null, array<string, array{string, DateTimeImmutable, string|null}>}|null
     */
    public function record(string $taskId): ?array
    {
        return $this->records[$taskId] ?? null;
    }

    /**
     * Writes the record of a task. Claiming, resolving and giving back all come through here, and
     * each is the one writer of that record, so none has to guard against the others.
     */
    public function write(
        string $taskId,
        DateTimeImmutable $time,
        TaskStatus $status,
        ?string $owner = null,
        ?DateTimeImmutable $at = null,
    ): void {
        $claimed = TaskStatus::Claimed === $status;
        $owner = $claimed ? $owner ?? ProcessOwner::current() : null;
        $at = $claimed ? $at ?? $time : null;
        $runKey = self::runKey($time);

        $previous = $this->records[$taskId] ?? null;
        $claims = $previous[4] ?? [];

        // The revision a run was first claimed under stays with it: starting the run, handing
        // it to a child, giving it back and claiming it again all come through here, and none
        // of them is a reason to say it was admitted under anything else.
        $admittedUnder = isset($claims[$runKey]) ? $claims[$runKey][2] : $this->taskRevisions[$taskId] ?? null;

        if ($claimed) {
            $claims[$runKey] = [$owner, $at, $admittedUnder];
            ksort($claims);
        } elseif (TaskStatus::Released === $status) {
            $claims[$runKey] = ['', $time, $admittedUnder];
            ksort($claims);
        } else {
            unset($claims[$runKey]);
        }

        // Resolving an earlier run of a catch-up must not move the task's position behind a
        // later run that has already been recorded.
        if (null !== $previous && $previous[0] > $time && !$claimed) {
            $time = $previous[0];

            if (isset($claims[self::runKey($time)])) {
                [$claimOwner, $claimAt] = $claims[self::runKey($time)];
                $status = '' === $claimOwner ? TaskStatus::Released : TaskStatus::Claimed;
                $owner = '' === $claimOwner ? null : $claimOwner;
                $at = '' === $claimOwner ? null : $claimAt;
            } else {
                $status = $previous[1];
                $owner = $previous[2];
                $at = $previous[3];
            }
        } elseif ([] !== $claims && !$claimed && TaskStatus::Released !== $status) {
            $lastClaimKey = array_key_last($claims);
            $lastClaimTime = DateTimeImmutable::createFromFormat('U.u', $lastClaimKey);

            if ($lastClaimTime instanceof DateTimeImmutable && $lastClaimTime >= $time) {
                [$claimOwner, $claimAt] = $claims[$lastClaimKey];
                $time = $lastClaimTime;
                $status = '' === $claimOwner ? TaskStatus::Released : TaskStatus::Claimed;
                $owner = '' === $claimOwner ? null : $claimOwner;
                $at = '' === $claimOwner ? null : $claimAt;
            }
        }

        $this->records[$taskId] = [$time, $status, $owner, $at, $claims];
        $this->trackClaimedTask($taskId);

        if (null === $this->cache) {
            return;
        }

        $state = [
            'time' => $time->format('U.u'),
            'status' => $status->value,
            'owner' => $owner,
            'at' => $at?->format('U.u'),
        ];

        // Beside the owner and the moment, for the one claim a record without a list of them
        // stands for. Left out where there is none, so a record is what it was before a claim
        // carried a revision.
        $revision = $claims[self::runKey($time)][2] ?? null;

        if (null !== $revision) {
            $state['revision'] = $revision;
        }

        if ($this->needsPersistedClaims($this->records[$taskId])) {
            $persistedClaims = [];

            foreach ($claims as $claimKey => [$claimOwner, $claimAt, $claimRevision]) {
                $persistedClaims[$claimKey] = [
                    'owner' => '' === $claimOwner ? null : $claimOwner,
                    'at' => '' === $claimOwner ? null : $claimAt->format('U.u'),
                ];

                if (null !== $claimRevision) {
                    $persistedClaims[$claimKey]['revision'] = $claimRevision;
                }
            }

            $state['claims'] = $persistedClaims;
        }

        if (!$this->cache->set($this->taskKey($taskId), $state)) {
            throw new RuntimeException(sprintf(
                'Unable to persist the checkpoint of task "%s" of schedule "%s".',
                $taskId,
                $this->scheduleName,
            ));
        }
    }

    /**
     * Restarts the reclaim window of a claimed run at the moment the run actually begins.
     *
     * A run claimed as it is handed out may then wait for a free process slot. Charging that wait
     * against the window would hand the run out a second time while the process holding it is
     * still about to start it, so the window counts from here instead of from the claim.
     *
     * Anything but this process's own claim of this very run is left alone: the record has moved
     * on, and whoever moved it is the one that owns it now.
     *
     * @return bool Whether the run is still this process's to start. False means the wait for a
     * free slot outlasted the claim and another process has taken the run over, so starting it
     * here would run it twice.
     */
    public function markStarted(string $taskId, DateTimeImmutable $time, DateTimeImmutable $at): bool
    {
        return $this->exclusively(fn(): bool => $this->startUnderLock($taskId, $time, $at));
    }

    /**
     * Hands the claim of a forked run over to the child process that is executing it, so a child
     * that outlives or dies independently of its parent is tracked by its own pid.
     */
    public function assignChildOwner(string $taskId, DateTimeImmutable $time, int $pid): void
    {
        $this->exclusively(function () use ($taskId, $time, $pid): void {
            $this->assignChildOwnerUnderLock($taskId, $time, $pid);
        });
    }

    /**
     * Records that the schedule was evaluated to the end, which is what lets a cron setup see the
     * window (lastTick, now] as still to cover. Only an uninterrupted tick reaches it.
     */
    public function markTick(DateTimeImmutable $now): void
    {
        // A process re-reading an older state must not drag the position back.
        if (null !== $this->time && $now <= $this->time) {
            return;
        }

        $this->writePosition($now);
    }

    /**
     * Records the point a schedule with no position yet starts from, before any of its runs are
     * emitted.
     *
     * Until a tick drains, the position is the only thing telling a task with no record of its
     * own where to resume. Without this, a first tick that dies partway would leave the runs it
     * never started with nothing behind them at all, and the process replacing it would seed
     * those tasks from its own now and step over them.
     */
    public function markInitialPosition(DateTimeImmutable $now): void
    {
        if (null !== $this->time) {
            return;
        }

        $this->writePosition($now);
    }

    /**
     * Where the task resumes for new runs after everything recorded so far.
     */
    public function resumePoint(string $taskId, DateTimeImmutable $now, DateInterval $reclaimAfter): ?DateTimeImmutable
    {
        $record = $this->records[$taskId] ?? null;

        if (null === $record) {
            return null;
        }

        return $record[0];
    }

    /**
     * Runs of the task that were handed back unstarted or whose claim can now be taken back, in
     * chronological order, to be put directly back on the schedule before the next trigger date.
     *
     * @return list<DateTimeImmutable>
     */
    public function pendingRuns(string $taskId, DateTimeImmutable $now, DateInterval $reclaimAfter): array
    {
        $record = $this->records[$taskId] ?? null;

        if (null === $record) {
            return [];
        }

        [$time, $status, , , $claims] = $record;

        if ([] === $claims) {
            if (TaskStatus::Released === $status || self::isReclaimable($record, $now, $reclaimAfter)) {
                return [$time];
            }

            return [];
        }

        $pending = [];

        foreach ($claims as $runKey => [$owner, $at, $admittedUnder]) {
            if (!$this->isAdmittedUnderThisRevision($taskId, $admittedUnder)) {
                continue;
            }

            if ('' === $owner || self::isClaimReclaimable($owner, $at, $now, $reclaimAfter)) {
                $runTime = DateTimeImmutable::createFromFormat('U.u', $runKey);

                if ($runTime instanceof DateTimeImmutable) {
                    $pending[] = $runTime;
                }
            }
        }

        return $pending;
    }

    /**
     * Whether any record is a claim there is no longer any point in waiting on. A heap built while
     * a claim held has to be rebuilt once that stops being true, or the run it stands for is never
     * handed out by a scheduler that keeps running.
     */
    public function hasReclaimableClaim(DateTimeImmutable $now, DateInterval $reclaimAfter): bool
    {
        foreach ($this->claimedTasks as $taskId => $_) {
            $record = $this->records[$taskId] ?? null;

            if (null !== $record && $this->hasReclaimableInRecord($taskId, $record, $now, $reclaimAfter)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The earliest moment an active claim of the schedule can be taken back by the reclaim window,
     * so a sleeping daemon wakes up to reclaim it even when the task's next trigger run is later.
     */
    public function nextReclaimDate(DateTimeImmutable $now, DateInterval $reclaimAfter): ?DateTimeImmutable
    {
        $earliest = null;

        foreach ($this->claimedTasks as $taskId => $_) {
            $record = $this->records[$taskId] ?? null;

            if (null === $record) {
                continue;
            }

            foreach ($this->claimDeadlines($taskId, $record, $now, $reclaimAfter) as $deadline) {
                if (null === $earliest || $deadline < $earliest) {
                    $earliest = $deadline;
                }
            }
        }

        return $earliest;
    }

    /**
     * The claims nobody has resolved, counted by what a process taking the schedule over does
     * about each. None of it waits for a process to end:
     *
     * - `reclaimable`: the process holding the run is gone, or its reclaim window has run out.
     *   The run is handed out again by the tick that asks.
     * - `live`: the process is known to be there. The run is left to it, and to the window.
     * - `unknown`: the process cannot be asked about. The run is left to the window.
     * - `otherRevision`: the run was admitted under another revision and is left as it is.
     *
     * A run that was given back is due, not unresolved, and is not counted.
     *
     * @return array{reclaimable: int, live: int, unknown: int, otherRevision: int}
     */
    public function unresolvedClaims(DateTimeImmutable $now, DateInterval $reclaimAfter): array
    {
        $found = ['reclaimable' => 0, 'live' => 0, 'unknown' => 0, 'otherRevision' => 0];

        foreach ($this->claimedTasks as $taskId => $_) {
            foreach ($this->records[$taskId][4] ?? [] as [$owner, $at, $admittedUnder]) {
                if ('' === $owner) {
                    continue;
                }

                if (!$this->isAdmittedUnderThisRevision($taskId, $admittedUnder)) {
                    ++$found['otherRevision'];
                } elseif (self::isClaimReclaimable($owner, $at, $now, $reclaimAfter)) {
                    ++$found['reclaimable'];
                } elseif (ProcessOwner::isLive($owner)) {
                    ++$found['live'];
                } else {
                    ++$found['unknown'];
                }
            }
        }

        return $found;
    }

    /**
     * Records what became of a claimed run, if the state still holds this process's claim of it.
     *
     * An outcome arrives long after the claim was made, and by then the task may have been taken
     * over: the claim ran out of window, or the run after it was already handed out and finished
     * elsewhere. Writing the outcome anyway would move the record behind a run that is over, and
     * hand that run out again.
     */
    public function resolve(string $taskId, DateTimeImmutable $time, TaskStatus $status, ?int $childPid = null): void
    {
        $this->exclusively(function () use ($taskId, $time, $status, $childPid): void {
            $this->resolveUnderLock($taskId, $time, $status, $childPid);
        });
    }

    /**
     * Hands a claimed run back, leaving it due. A later run than the one on record is dropped the
     * same way, so giving back several leaves the task resuming before the earliest of them.
     */
    public function giveBack(string $taskId, DateTimeImmutable $time): void
    {
        $this->exclusively(function () use ($taskId, $time): void {
            $this->giveBackUnderLock($taskId, $time);
        });
    }

    /**
     * Carries out a read, a decision made on what it says, and the write that follows from it,
     * with nobody else writing the state in between.
     *
     * Reading the record back is not enough on its own: between that read and the write, another
     * scheduler can finish a later run of the same task, and the write then puts the record back
     * where that run started. The claim is made under the schedule lock, and so is what is
     * recorded about it afterwards.
     *
     * A tick holds the lock from the moment it starts generating, and a sequential run is
     * resolved inside that, so the lock is taken here only when this process is not already
     * holding it: a lock is not reentrant and taking it twice would wait on this process.
     *
     * Open to the generator as well, for a step that has to ask who is planning the schedule
     * and act on the answer with nobody taking the schedule over in between.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function exclusively(callable $operation): mixed
    {
        if ($this->locked || null === $this->lock) {
            return $operation();
        }

        // Waiting, unlike the tick, which moves on to let another process run the schedule: what
        // became of a run that already happened has to be recorded, and whoever holds the lock
        // holds it for a read and a write.
        if (!$this->lock->acquire(self::WRITE_LOCK_TIMEOUT_SECONDS)) {
            throw new LockTimeoutException(sprintf(
                'Unable to record the outcome of a run of schedule "%s": the schedule lock was held'
                . ' for longer than %d seconds.',
                $this->scheduleName,
                self::WRITE_LOCK_TIMEOUT_SECONDS,
            ));
        }

        $this->locked = true;

        try {
            return $operation();
        } finally {
            $this->locked = false;
            $this->lock->release();
        }
    }

    private function startUnderLock(string $taskId, DateTimeImmutable $time, DateTimeImmutable $at): bool
    {
        $this->reread($taskId);

        $record = $this->records[$taskId] ?? null;

        if (null === $record) {
            return false;
        }

        [$recordTime, $status, $owner, , $claims] = $record;
        $runKey = self::runKey($time);

        if (isset($claims[$runKey])) {
            if (ProcessOwner::current() !== $claims[$runKey][0]) {
                return false;
            }
        } elseif (TaskStatus::Claimed !== $status || ProcessOwner::current() !== $owner || $time > $recordTime) {
            return false;
        }

        $this->write($taskId, $time, TaskStatus::Claimed, ProcessOwner::current(), $at);

        return true;
    }

    private function assignChildOwnerUnderLock(string $taskId, DateTimeImmutable $time, int $pid): void
    {
        $this->reread($taskId);

        $record = $this->records[$taskId] ?? null;

        if (null === $record) {
            return;
        }

        [$recordTime, $status, $owner, $at, $claims] = $record;
        $runKey = self::runKey($time);
        $childOwner = ProcessOwner::host() . '/' . $pid;

        if (isset($claims[$runKey])) {
            if (ProcessOwner::current() !== $claims[$runKey][0]) {
                return;
            }

            $at = $claims[$runKey][1];
        } elseif (TaskStatus::Claimed !== $status || ProcessOwner::current() !== $owner || $time != $recordTime) {
            return;
        }

        $this->write($taskId, $time, TaskStatus::Claimed, $childOwner, $at ?? $time);
    }

    private function resolveUnderLock(string $taskId, DateTimeImmutable $time, TaskStatus $status, ?int $childPid = null): void
    {
        $this->reread($taskId);

        $record = $this->records[$taskId] ?? null;

        if (null === $record) {
            return;
        }

        [$recordTime, $recordStatus, $owner, , $claims] = $record;
        $runKey = self::runKey($time);

        if (isset($claims[$runKey])) {
            if (!$this->isOurOwner($claims[$runKey][0], $childPid)) {
                return;
            }

            $this->write($taskId, $time, $status);

            return;
        }

        if (TaskStatus::Claimed !== $recordStatus || !$this->isOurOwner($owner, $childPid) || $time != $recordTime) {
            return;
        }

        $this->write($taskId, $time, $status);
    }

    private function giveBackUnderLock(string $taskId, DateTimeImmutable $time): void
    {
        $this->reread($taskId);

        $record = $this->records[$taskId] ?? null;

        if (null === $record) {
            return;
        }

        [$recordTime, $recordStatus, $owner, , $claims] = $record;
        $runKey = self::runKey($time);

        if (isset($claims[$runKey])) {
            if (ProcessOwner::current() !== $claims[$runKey][0]) {
                return;
            }

            $this->write($taskId, $time, TaskStatus::Released);

            return;
        }

        if (TaskStatus::Claimed !== $recordStatus || ProcessOwner::current() !== $owner || $time > $recordTime) {
            return;
        }

        $this->write($taskId, $time, TaskStatus::Released);
    }

    private function isOurOwner(?string $owner, ?int $childPid): bool
    {
        if (null === $owner) {
            return false;
        }

        if (ProcessOwner::current() === $owner) {
            return true;
        }

        return null !== $childPid && (ProcessOwner::host() . '/' . $childPid) === $owner;
    }

    /** Replaces the record of one task with what the shared state holds for it now. */
    private function reread(string $taskId): void
    {
        if (null === $this->cache) {
            return;
        }

        /** @var mixed $stored */
        $stored = $this->cache->get($this->taskKey($taskId));

        if (null === $stored && $this->isSpelledOtherwise()) {
            /** @var mixed $stored */
            $stored = $this->cache->get($this->taskKeyAsSpelled($taskId));
        }

        $before = $this->records[$taskId] ?? null;

        if (null === $stored) {
            unset($this->records[$taskId]);
        } else {
            $this->records[$taskId] = $this->readRecord($stored, $taskId);
        }

        $this->trackClaimedTask($taskId);

        // The revision is what tells a generator its cached pending work is stale, and load()
        // can only see a change by comparing what it read against what is held. Rereading one
        // record has already replaced it, so the change would be invisible there: a generator
        // would keep a heap built from the record this call just replaced and emit a run that
        // another process has since recorded as done.
        if (($this->records[$taskId] ?? null) != $before) {
            ++$this->revision;
        }
    }

    private function writePosition(DateTimeImmutable $now): void
    {
        $this->time = $now;

        if (null === $this->cache) {
            return;
        }

        if (!$this->cache->set($this->cacheKey(), ['time' => $now->format('U.u')])) {
            throw new RuntimeException(
                sprintf('Unable to persist the checkpoint of schedule "%s".', $this->scheduleName),
            );
        }
    }

    /**
     * @phpstan-param Record $record
     */
    private static function isReclaimable(array $record, DateTimeImmutable $now, DateInterval $reclaimAfter): bool
    {
        [, $status, $owner, $at] = $record;

        if (TaskStatus::Claimed !== $status) {
            return false;
        }

        return (null !== $owner && ProcessOwner::isGone($owner))
            || (null !== $at && $at->add($reclaimAfter) <= $now);
    }

    private static function isClaimReclaimable(
        string $owner,
        DateTimeImmutable $at,
        DateTimeImmutable $now,
        DateInterval $reclaimAfter,
    ): bool {
        return ('' !== $owner && ProcessOwner::isGone($owner))
            || $at->add($reclaimAfter) <= $now;
    }

    /**
     * @phpstan-param Record $record
     */
    private function hasReclaimableInRecord(
        string $taskId,
        array $record,
        DateTimeImmutable $now,
        DateInterval $reclaimAfter,
    ): bool {
        [, , , , $claims] = $record;

        if ([] === $claims) {
            return self::isReclaimable($record, $now, $reclaimAfter);
        }

        foreach ($claims as [$owner, $at, $admittedUnder]) {
            if ('' !== $owner
                && $this->isAdmittedUnderThisRevision($taskId, $admittedUnder)
                && self::isClaimReclaimable($owner, $at, $now, $reclaimAfter)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @phpstan-param Record $record
     *
     * @return list<DateTimeImmutable>
     */
    private function claimDeadlines(
        string $taskId,
        array $record,
        DateTimeImmutable $now,
        DateInterval $reclaimAfter,
    ): array {
        [, $status, $owner, $at, $claims] = $record;

        if ([] === $claims) {
            if (TaskStatus::Claimed !== $status || null === $at) {
                return [];
            }

            if (null !== $owner && ProcessOwner::isGone($owner)) {
                return [$now];
            }

            return [$at->add($reclaimAfter)];
        }

        $deadlines = [];

        foreach ($claims as [$claimOwner, $claimAt, $admittedUnder]) {
            // A claim this process will not take back is nothing to wake up for.
            if ('' === $claimOwner || !$this->isAdmittedUnderThisRevision($taskId, $admittedUnder)) {
                continue;
            }

            $deadlines[] = ProcessOwner::isGone($claimOwner) ? $now : $claimAt->add($reclaimAfter);
        }

        return $deadlines;
    }

    /**
     * Whether a run was claimed under the revision its task has in this process. A claim
     * written before claims carried a revision has none, and is read as made under whichever
     * revision finds it: there is nothing to say otherwise, and leaving it would leave every
     * run that was in flight through an upgrade never handed out again.
     */
    private function isAdmittedUnderThisRevision(string $taskId, ?string $admittedUnder): bool
    {
        $revision = $this->taskRevisions[$taskId] ?? null;

        return null === $admittedUnder || null === $revision || $admittedUnder === $revision;
    }

    private function trackClaimedTask(string $taskId): void
    {
        $record = $this->records[$taskId] ?? null;

        if (null !== $record && self::recordHasActiveClaim($record)) {
            $this->claimedTasks[$taskId] = true;
        } else {
            unset($this->claimedTasks[$taskId]);
        }
    }

    /**
     * @phpstan-param Record $record
     */
    private static function recordHasActiveClaim(array $record): bool
    {
        [, $status, , , $claims] = $record;

        if (TaskStatus::Claimed === $status) {
            return true;
        }

        foreach ($claims as [$owner]) {
            if ('' !== $owner) {
                return true;
            }
        }

        return false;
    }

    /**
     * @phpstan-param Record $record
     */
    private function needsPersistedClaims(array $record): bool
    {
        [$time, $status, $owner, $at, $claims] = $record;

        if ([] === $claims) {
            return false;
        }

        if (count($claims) > 1) {
            return true;
        }

        $runKey = self::runKey($time);

        if (!isset($claims[$runKey])) {
            return true;
        }

        [$claimOwner, $claimAt] = $claims[$runKey];

        if ('' === $claimOwner) {
            return TaskStatus::Released !== $status;
        }

        return TaskStatus::Claimed !== $status || $owner !== $claimOwner || $at != $claimAt;
    }

    /**
     * The key a run of a task is held under: its date to the microsecond.
     *
     * @return non-empty-string
     */
    private static function runKey(DateTimeImmutable $time): string
    {
        return $time->format('U.u');
    }

    private function load(): void
    {
        if (null === $this->cache) {
            return;
        }

        $taskKeys = [];
        /** @var array<string, string> $keysAsSpelled Key under the canonical name to the one under the name as spelled. */
        $keysAsSpelled = [];

        foreach ($this->taskIds as $taskId) {
            $taskKeys[$this->taskKey($taskId)] = $taskId;
        }

        // A checkpoint written before the keys were built from the canonical name sits under
        // the name as it was spelled. Read only where nothing has been written under the
        // canonical name yet, and never written: what is recorded from here on goes where every
        // spelling reads it.
        if ($this->isSpelledOtherwise()) {
            $keysAsSpelled[$this->cacheKey()] = $this->cacheKeyAsSpelled();

            foreach ($taskKeys as $key => $taskId) {
                $keysAsSpelled[$key] = $this->taskKeyAsSpelled($taskId);
            }
        }

        $values = [];
        $keys = [$this->cacheKey(), ...array_keys($taskKeys), ...array_values($keysAsSpelled)];

        /** @var mixed $value */
        foreach ($this->cache->getMultiple($keys) as $key => $value) {
            $values[$key] = $value;
        }

        foreach ($keysAsSpelled as $key => $keyAsSpelled) {
            $values[$key] ??= $values[$keyAsSpelled] ?? null;
        }

        $time = $this->readPosition($values[$this->cacheKey()] ?? null);
        $records = [];

        foreach ($taskKeys as $key => $taskId) {
            /** @var mixed $stored */
            $stored = $values[$key] ?? null;

            if (null !== $stored) {
                $records[$taskId] = $this->readRecord($stored, $taskId);
            }
        }

        if ($time == $this->time && $records == $this->records) {
            return;
        }

        $this->time = $time;
        $this->records = $records;
        $this->claimedTasks = [];

        foreach ($this->records as $taskId => $_) {
            $this->trackClaimedTask($taskId);
        }

        ++$this->revision;
    }

    private function readPosition(mixed $state): ?DateTimeImmutable
    {
        if (null === $state) {
            return null;
        }

        // A position written before the runs were recorded per task carries the place, or the
        // ids, of the runs emitted at its time alongside it. Only the time is read, so those
        // runs are left as emitted and an upgrade resumes after them without replaying any.
        if (!is_array($state) || !isset($state['time']) || !is_string($state['time'])) {
            throw new RuntimeException(
                sprintf('The checkpoint of schedule "%s" holds an unexpected payload.', $this->scheduleName),
            );
        }

        return DateTimeImmutable::createFromFormat('U.u', $state['time']) ?: null;
    }

    /**
     * @phpstan-return Record
     *
     * @return array{DateTimeImmutable, TaskStatus, string|null, DateTimeImmutable|null, array<string, array{string, DateTimeImmutable, string|null}>}
     */
    private function readRecord(mixed $stored, string $taskId): array
    {
        // A record written before a run carried what became of it holds the time on its own.
        // Such a run is over either way, so it reads as done and the task resumes after it.
        $status = TaskStatus::Done;
        $owner = null;
        $at = null;
        $revision = null;
        $claims = [];

        if (is_array($stored)) {
            if (!isset($stored['time'], $stored['status']) || !is_string($stored['status'])) {
                throw new RuntimeException($this->unexpectedTaskPayload($taskId));
            }

            $status = TaskStatus::tryFrom($stored['status']);

            if (null === $status) {
                throw new RuntimeException($this->unexpectedTaskPayload($taskId));
            }

            /** @var mixed $holder */
            $holder = $stored['owner'] ?? null;

            if (null !== $holder && !is_string($holder)) {
                throw new RuntimeException($this->unexpectedTaskPayload($taskId));
            }

            /** @var mixed $claimedAt */
            $claimedAt = $stored['at'] ?? null;

            if (null !== $claimedAt) {
                $at = is_string($claimedAt) ? DateTimeImmutable::createFromFormat('U.u', $claimedAt) : false;

                if (!$at instanceof DateTimeImmutable) {
                    throw new RuntimeException($this->unexpectedTaskPayload($taskId));
                }
            }

            /** @var mixed $revision */
            $revision = $stored['revision'] ?? null;

            if (null !== $revision && !is_string($revision)) {
                throw new RuntimeException($this->unexpectedTaskPayload($taskId));
            }

            /** @var mixed $storedClaims */
            $storedClaims = $stored['claims'] ?? null;

            if (null !== $storedClaims) {
                if (!is_array($storedClaims)) {
                    throw new RuntimeException($this->unexpectedTaskPayload($taskId));
                }

                /** @var mixed $claimEntry */
                foreach ($storedClaims as $claimKey => $claimEntry) {
                    if (!is_string($claimKey) || !is_array($claimEntry)) {
                        throw new RuntimeException($this->unexpectedTaskPayload($taskId));
                    }

                    $claimTime = DateTimeImmutable::createFromFormat('U.u', $claimKey);

                    if (!$claimTime instanceof DateTimeImmutable) {
                        throw new RuntimeException($this->unexpectedTaskPayload($taskId));
                    }

                    /** @var mixed $claimOwner */
                    $claimOwner = $claimEntry['owner'] ?? null;

                    if (null !== $claimOwner && !is_string($claimOwner)) {
                        throw new RuntimeException($this->unexpectedTaskPayload($taskId));
                    }

                    /** @var mixed $claimRevision */
                    $claimRevision = $claimEntry['revision'] ?? null;

                    if (null !== $claimRevision && !is_string($claimRevision)) {
                        throw new RuntimeException($this->unexpectedTaskPayload($taskId));
                    }

                    /** @var mixed $claimAtRaw */
                    $claimAtRaw = $claimEntry['at'] ?? null;
                    $claimAt = $claimTime;

                    if (null !== $claimAtRaw) {
                        $parsedAt = is_string($claimAtRaw)
                            ? DateTimeImmutable::createFromFormat('U.u', $claimAtRaw)
                            : false;

                        if (!$parsedAt instanceof DateTimeImmutable) {
                            throw new RuntimeException($this->unexpectedTaskPayload($taskId));
                        }

                        $claimAt = $parsedAt;
                    }

                    $claims[$claimKey] = [$claimOwner ?? '', $claimAt, $claimRevision];
                }

                ksort($claims);
            }

            $owner = $holder;
            /** @var mixed $stored */
            $stored = $stored['time'];
        }

        $time = is_string($stored) ? DateTimeImmutable::createFromFormat('U.u', $stored) : false;

        if (!$time instanceof DateTimeImmutable) {
            throw new RuntimeException($this->unexpectedTaskPayload($taskId));
        }

        if ([] === $claims) {
            if (TaskStatus::Claimed === $status && null !== $owner) {
                $claims[self::runKey($time)] = [$owner, $at ?? $time, $revision];
            } elseif (TaskStatus::Released === $status) {
                $claims[self::runKey($time)] = ['', $time, $revision];
            }
        }

        return [$time, $status, $owner, $at, $claims];
    }

    private function unexpectedTaskPayload(string $taskId): string
    {
        return sprintf(
            'The checkpoint of task "%s" of schedule "%s" holds an unexpected payload.',
            $taskId,
            $this->scheduleName,
        );
    }

    private function cacheKey(): string
    {
        return self::CACHE_KEY_PREFIX . $this->canonicalName;
    }

    /** Whether the name of the schedule is spelled any other way than its canonical name. */
    private function isSpelledOtherwise(): bool
    {
        return $this->scheduleName !== $this->canonicalName;
    }

    /** Where the position was kept before the keys were built from the canonical name. */
    private function cacheKeyAsSpelled(): string
    {
        return self::CACHE_KEY_PREFIX . $this->scheduleName;
    }

    /** Where the record of a task was kept before the keys were built from the canonical name. */
    private function taskKeyAsSpelled(string $taskId): string
    {
        return self::CACHE_KEY_PREFIX . hash('xxh3', $this->scheduleName) . '_' . hash('xxh3', $taskId);
    }

    /**
     * The key a task keeps its record under.
     *
     * Both halves of the identity are hashed rather than spelled out: {@see
     * \Yiisoft\Scheduler\RecurringTask::withId()} takes any string and a schedule name is as
     * free, while PSR-16 reserves `{}()/\@:` in a key and guarantees keys only up to 64
     * characters. Two fixed-width hashes hold a task key at 57 of them however long the schedule
     * and the task are named, and still leave the tasks of one schedule a shared prefix.
     */
    private function taskKey(string $taskId): string
    {
        return self::CACHE_KEY_PREFIX . hash('xxh3', $this->canonicalName) . '_' . hash('xxh3', $taskId);
    }
}
