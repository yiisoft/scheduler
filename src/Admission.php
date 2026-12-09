<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler;

use DateTimeImmutable;
use Yiisoft\Scheduler\Ledger\ExecutionIdentity;

use function array_diff_key;
use function array_keys;
use function count;
use function min;

/**
 * Whether an occurrence of this schedule can be started now.
 *
 * Two questions, kept together because they are one: whether the task is already running, and
 * whether the source has room for another execution. They are answered from the ledger, so what
 * another planner holds, and what this one held before it was restarted, count as much as what
 * it started a minute ago.
 *
 * An execution counts from the moment a planner takes the right to launch it rather than from
 * the moment a process exists, because the gap between the two is exactly where a planner dies
 * and leaves a worker nobody wrote down. It stops counting when the execution gives its process
 * up, which recovery does for a planner that cannot.
 *
 * One of these belongs to one tick. The executions are read once, the first time something is
 * asked of it, and what this planner claims afterwards is added to them: a tick that starts ten
 * runs does not read the ledger ten times to find that out.
 *
 * What this process knows for itself is put beside what was read, by the identity of the
 * execution. A run it still has a child for counts whether or not the read shows it, and one it
 * has given the process of back does not count although the read still does: the read may come
 * from a replica that is behind, and it is a moment old by the second decision of a tick anyway.
 *
 * Both answers are best effort between planners. Two of them reading at the same time see the
 * same executions, and each may then start a different occurrence: of a source with one slot
 * left, or of a task that does not overlap itself. The ledger settles one occurrence at a time,
 * which is what keeps two planners off one run, and not how many runs a source or a task has
 * going. A capacity is how much work a source starts, not a lock; a source that needs the
 * stricter answer is planned from one process.
 */
final class Admission
{
    /**
     * How many executions are read in one page of the survey below.
     */
    private const PAGE = 100;

    /**
     * The most executions a survey reads before it gives up on an exact answer.
     *
     * A source with more than this under way is one whose executions nobody is giving back,
     * which is recovery's business rather than this tick's. The tick then answers that there is
     * no room, and that it cannot tell whether a task is running.
     */
    private const SURVEY_LIMIT = 1_000;

    /**
     * @var array<string, ExecutionIdentity>|null What the ledger says is under way, by key.
     */
    private ?array $surveyed = null;

    /**
     * Whether the survey above stopped at its bound rather than at the end of what is under way.
     */
    private bool $truncated = false;

    /**
     * @var array<string, ExecutionIdentity> What this process has under way, by key: the runs it
     * had a child for when the tick began, and the ones it has claimed since.
     */
    private array $local = [];

    /**
     * @var array<array-key, true> The executions this process gave the process of back, by key.
     */
    private array $released = [];

    /**
     * @var list<int|string> The keys of the executions given back before the survey that the
     * survey, read to its end, did not show.
     */
    private array $caughtUp = [];

    /**
     * @param list<ExecutionIdentity> $running The runs of this schedule this process has a child
     * for.
     * @param list<int|string> $released The keys of the executions whose process it has given back
     * and that a read of the ledger may still show holding one.
     */
    public function __construct(
        private readonly Schedule $schedule,
        array $running = [],
        array $released = [],
    ) {
        foreach ($running as $identity) {
            $this->local[$identity->key()] = $identity;
        }

        foreach ($released as $key) {
            $this->released[$key] = true;
        }
    }

    /**
     * Whether another execution of this task is known to be under way.
     *
     * The occurrence being decided is left out of the answer: it was admitted a moment ago and
     * is not an earlier run of itself. False is only the whole answer where
     * {@see isConclusive()} says the survey was.
     */
    public function isTaskRunning(string $taskId, DateTimeImmutable $occurrence): bool
    {
        foreach ($this->underWay() as $identity) {
            if ($identity->taskId === $taskId && $identity->occurrence != $occurrence) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether everything under way was read, so that a task not found among it is not running.
     *
     * A survey that stopped at its bound has not seen the rest, and what it has not seen may be
     * the task being asked about. That is not a reason to call the task running: the caller
     * would record a run as skipped on the strength of rows it never read.
     */
    public function isConclusive(): bool
    {
        $this->survey();

        return !$this->truncated;
    }

    /**
     * Whether the source has room for one more execution.
     *
     * @param int $localRunning How many runs of this schedule this process has going, for a
     * schedule with no ledger to answer from.
     */
    public function hasRoom(int $localRunning): bool
    {
        $capacity = $this->schedule->getCapacity();

        if (null === $capacity) {
            return true;
        }

        if (null === $this->schedule->getLedgerQueries()) {
            // Nothing durable to count, so the only executions this schedule knows about are
            // the ones this process is running.
            return $localRunning < $capacity;
        }

        $underWay = $this->underWay();

        // Asked after the survey, which is what sets it: the first decision of a tick is held
        // to the same bound as the ones behind it.
        if ($this->truncated) {
            return false;
        }

        return count($underWay) < $capacity;
    }

    /**
     * Counts a run this planner has taken the right to launch, so that the runs behind it in
     * the same tick are decided against a source that already holds it.
     */
    public function claimed(ExecutionIdentity $identity): void
    {
        $this->local[$identity->key()] = $identity;
    }

    /**
     * Stops counting a run this planner claimed and then did not start, so that the room it
     * took comes back within the tick that took it.
     */
    public function gaveUp(ExecutionIdentity $identity): void
    {
        unset($this->local[$identity->key()]);
    }

    /**
     * Stops counting a run whose process this planner collected and gave back in the ledger,
     * whatever the survey read before that says of it.
     */
    public function released(ExecutionIdentity $identity): void
    {
        unset($this->local[$identity->key()]);
        $this->released[$identity->key()] = true;
    }

    /**
     * The executions given back that a complete survey no longer shows as under way: the read
     * has caught up with them, and there is nothing left to hold against it.
     *
     * Only the ones given back before the survey was made. One given back after it was not
     * there for the survey to show or leave out, so its absence says nothing.
     *
     * @return list<int|string> Their keys. Empty where nothing was surveyed, or not all of it.
     */
    public function caughtUp(): array
    {
        return $this->caughtUp;
    }

    /**
     * Everything known to be under way: what the ledger showed and this process has not given
     * back since, and what this process holds whether or not the ledger showed it.
     *
     * @return array<string, ExecutionIdentity>
     */
    private function underWay(): array
    {
        return $this->local + array_diff_key($this->survey(), $this->released);
    }

    /**
     * The executions of this source the ledger says are under way.
     *
     * @return array<string, ExecutionIdentity>
     */
    private function survey(): array
    {
        if (null !== $this->surveyed) {
            return $this->surveyed;
        }

        $queries = $this->schedule->getLedgerQueries();

        if (null === $queries) {
            return $this->surveyed = [];
        }

        $found = [];
        $after = null;
        $read = 0;

        while ($read < self::SURVEY_LIMIT) {
            /** @var positive-int $size The loop runs while fewer than the bound are read. */
            $size = min(self::PAGE, self::SURVEY_LIMIT - $read);
            $page = $queries->occupying($this->schedule->getName(), $size, $after);
            $read += count($page);

            foreach ($page as $record) {
                $found[$record->identity->key()] = $record->identity;
                $after = $record->identity;
            }

            // A page shorter than the one asked for is the end of what is under way.
            if (count($page) < $size) {
                $this->caughtUp = array_keys(array_diff_key($this->released, $found));

                return $this->surveyed = $found;
            }
        }

        $this->truncated = true;

        return $this->surveyed = $found;
    }
}
