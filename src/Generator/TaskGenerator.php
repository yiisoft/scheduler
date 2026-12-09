<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Generator;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\MissedRuns;
use Yiisoft\Scheduler\RecurringTask;
use Yiisoft\Scheduler\Schedule;
use Yiisoft\Scheduler\TaskContext;
use Yiisoft\Scheduler\TaskStatus;

use function array_map;
use function count;
use function end;

/**
 * Computes which tasks of a schedule are due, in run order.
 *
 * A min-heap of pending runs, each task seeded from the record of its own last emitted run, so
 * a process that was down re-discovers the runs it missed and leaves the ones already emitted.
 *
 * @internal
 */
final class TaskGenerator
{
    private ?TriggerHeap $heap = null;
    private int $heapRevision = -1;
    private readonly Checkpoint $checkpoint;
    /** @var array<string, int> Task id to insertion index, ordering the runs of a shared due time. */
    private array $indices = [];

    public function __construct(
        private readonly Schedule $schedule,
        private readonly ClockInterface $clock,
    ) {
        $this->checkpoint = new Checkpoint($schedule->getName(), $schedule->getState(), $schedule->getLock());
    }

    public function getSchedule(): Schedule
    {
        return $this->schedule;
    }

    /**
     * Yields the due tasks as "TaskContext => RecurringTask" pairs.
     *
     * @return iterable<TaskContext, RecurringTask>
     */
    public function getTasks(): iterable
    {
        $now = $this->clock->now();

        if (!$this->checkpoint->acquire($this->taskIds())) {
            return;
        }

        try {
            $heap = $this->heap();
            /** @var array<string, int> $walked How far this tick has gone into each backlog. */
            $walked = [];
            /** @var array<string, true> $behind Tasks this tick found a missed run of. */
            $behind = [];
            $bounded = false;

            while (!$heap->isEmpty() && $heap->top()[0] <= $now) {
                $entry = $heap->extract();
                [$time, $index, $task, $advance] = $entry;

                // An entry the generator walked to from the checkpoint is a run nobody has
                // taken yet, and what becomes of it is the task's answer to make. One that is
                // not ($advance is false) is a run claimed by a process that did not resolve
                // it: already admitted work, which belongs to recovery rather than to catch-up,
                // so it is handed out whatever the answer was.
                $yield = true;
                $skippedAt = null;
                $nextTime = $task->getTrigger()->getNextRunDate($time);
                [$missedRuns, $limit] = $this->schedule->missedRunsOf($task);

                if ($advance) {
                    // The limit bounds the walk from the checkpoint, and a run handed out
                    // again was not walked to.
                    $walked[$task->getId()] = ($walked[$task->getId()] ?? 0) + 1;

                    // $behind ends with the tick. One that ended partway through the missed
                    // runs of a task leaves the rest to be found without the ones before them,
                    // so a run already due at the moment of that tick is skipped on the record
                    // it left. The runs that came due since are not judged by it: they are
                    // missed, or not, among themselves.
                    if (MissedRuns::Skip === $missedRuns) {
                        $skippedAt = $this->checkpoint->skippedAt($task->getId());
                    }
                }

                $leftSkipped = null !== $skippedAt && $time <= $skippedAt;

                if (null !== $nextTime) {
                    if ($nextTime <= $time) {
                        throw new LogicException('A trigger must return a date strictly after the given one.');
                    }

                    if ($advance) {
                        if ($walked[$task->getId()] < $limit || $this->isNewestDue($task, $nextTime, $now)) {
                            $heap->insert([$nextTime, $index, $task, true]);
                        } else {
                            // The task is left with a backlog, while the runs held here are the
                            // ones this tick emitted and nothing more. Only a write by another
                            // process moves the revision they are kept against, so a scheduler
                            // outliving its ticks would hold an empty heap over work nobody else
                            // is going to touch, and the rest of the replay would wait for a
                            // restart. Dropped as the bound is reached rather than once the tick
                            // is over, which an exception or a caller that stops reading never
                            // gets to. This tick carries on over the heap it already has.
                            $this->heap = null;
                        }
                    }


                    // A run of this task is due after this one, so this one was missed: the
                    // scheduler reached it only once the next had already come round.
                    if ($advance && !$leftSkipped && $nextTime <= $now) {
                        $behind[$task->getId()] = true;
                        $yield = MissedRuns::All === $missedRuns;
                    }
                }

                // The newest run due of a task that fell behind. Skip says the task does not
                // catch up at all, so this one goes the way of the runs before it.
                if ($yield && $advance && MissedRuns::Skip === $missedRuns && isset($behind[$task->getId()])) {
                    $yield = false;
                }

                if ($leftSkipped) {
                    // Recorded at the moment it was already skipped by, not at this one: the
                    // runs that came due in between would read as missed with it otherwise.
                    $this->checkpoint->write($task->getId(), $time, TaskStatus::Skipped, at: $skippedAt);
                    continue;
                }

                if (!$yield) {
                    $this->checkpoint->write($task->getId(), $time, TaskStatus::Skipped, at: $now);
                    continue;
                }

                $context = new TaskContext($this->schedule->getName(), $task->getId(), $task->getTrigger(), $time, $nextTime);

                // Taken rather than due for anyone reading the schedule while this run is in
                // flight. resolve() says what became of it, release() gives it back.
                //
                // Stamped as the claim is made, not as the tick began: the runs of one tick are
                // handed out one after another, and the ones behind a slow task would otherwise
                // start out with their reclaim window already part spent.
                $this->checkpoint->write($task->getId(), $time, TaskStatus::Claimed, at: $this->clock->now());

                yield $context => $task;
            }

            // Reached only by a tick that drained the heap, so a process that died partway
            // leaves the runs it never started due. A task left at the bound above drained it
            // too, in the sense that matters here: it put nothing back, and what it did not
            // reach is still behind its own checkpoint for the next tick to find.
            $this->checkpoint->markTick($now);
        } finally {
            $this->checkpoint->release();
        }
    }

    /**
     * The soonest pending run of the schedule, if any.
     *
     * The daemon loop sleeps until this date instead of polling on a fixed interval. When the
     * schedule lock is held by another process, null is returned: that process is the one
     * driving the schedule, so there is nothing here to wake up for.
     */
    public function getNextRunDate(): ?DateTimeImmutable
    {
        if (!$this->checkpoint->acquire($this->taskIds())) {
            return null;
        }

        try {
            $heap = $this->heap();
            $next = $heap->isEmpty() ? null : $heap->top()[0];
            $reclaim = $this->checkpoint->nextReclaimDate($this->clock->now(), $this->schedule->getReclaimAfter());

            if (null === $reclaim) {
                return $next;
            }

            return null === $next || $reclaim < $next ? $reclaim : $next;
        } finally {
            $this->checkpoint->release();
        }
    }

    /** Records what became of a claimed run, once the consumer knows. */
    public function resolve(TaskContext $context, TaskStatus $status, ?int $childPid = null): void
    {
        $this->checkpoint->resolve($context->taskId, $context->triggeredAt, $status, $childPid);
    }

    /**
     * Restarts the reclaim window of a claimed run at the moment the run actually begins, for a
     * consumer that starts a run later than it took it.
     *
     * @return bool Whether the run is still this process's to start.
     */
    public function markStarted(TaskContext $context): bool
    {
        return $this->checkpoint->markStarted($context->taskId, $context->triggeredAt, $this->clock->now());
    }

    /**
     * Hands the claim of a forked run over to the child process that is executing it.
     */
    public function assignChildOwner(TaskContext $context, int $pid): void
    {
        $this->checkpoint->assignChildOwner($context->taskId, $context->triggeredAt, $pid);
    }

    /**
     * Gives a claimed run back, leaving it due. For a run known not to have been started at all,
     * as opposed to one whose outcome is merely unknown.
     */
    public function release(TaskContext $context): void
    {
        $this->checkpoint->giveBack($context->taskId, $context->triggeredAt);

        // The pending runs held here were worked out when this one had been handed out, and the
        // run after it is the only one of the task they still carry. Dropping them puts the run
        // just given back in front of this scheduler too, rather than only in front of the next
        // process to read the state.
        $this->heap = null;
    }

    /**
     * @return list<string>
     */
    private function taskIds(): array
    {
        if (!$this->schedule->isStateful()) {
            return [];
        }

        return array_map(static fn(RecurringTask $task): string => $task->getId(), $this->schedule->tasks());
    }

    /**
     * Whether this run is the newest one due of the task: the one the scheduler would be making
     * had it been there, rather than one of the runs it was away for.
     *
     * The bound counts the runs a task missed, and the newest run due is not one of them. A
     * tick stopping at its bound therefore still makes it, so that a task with a small bound
     * catches up to now in the tick that reaches now rather than one tick later.
     */
    private function isNewestDue(RecurringTask $task, DateTimeImmutable $time, DateTimeImmutable $now): bool
    {
        if ($time > $now) {
            return false;
        }

        $next = $task->getTrigger()->getNextRunDate($time);

        return null === $next || $next > $now;
    }

    private function heap(): TriggerHeap
    {
        $now = $this->clock->now();
        $reclaimAfter = $this->schedule->getReclaimAfter();

        // State read back replaces the pending runs: another process has moved on since they were
        // computed. So does a claim there is no longer any point in waiting on, which changes
        // where its task resumes without changing anything that was stored.
        if (null !== $this->heap
            && $this->heapRevision === $this->checkpoint->revision()
            && !$this->checkpoint->hasReclaimableClaim($now, $reclaimAfter)
        ) {
            return $this->heap;
        }

        $this->heapRevision = $this->checkpoint->revision();
        $this->heap = new TriggerHeap();
        $position = $this->checkpoint->time();

        if (null === $position) {
            // Nothing stored yet, so the runs about to be computed are the first this schedule
            // has ever had. Where they are computed from is written down before any of them is
            // emitted: a tick interrupted before it drains then leaves the runs it never started
            // behind a position, rather than behind nothing for the next process to seed from.
            $position = $now;
            $this->checkpoint->markInitialPosition($position);
        }

        foreach ($this->schedule->tasks() as $task) {
            $index = $this->indices[$task->getId()] ??= count($this->indices);
            $pendingRuns = $this->checkpoint->pendingRuns($task->getId(), $now, $reclaimAfter);

            foreach ($pendingRuns as $pendingTime) {
                $this->heap->insert([$pendingTime, $index, $task, false]);
            }

            // No record yet — newly added, or added while the schedule was down — means the
            // position of the schedule.
            $seedTime = $this->checkpoint->resumePoint($task->getId(), $now, $reclaimAfter) ?? $position;

            if ([] !== $pendingRuns) {
                $lastPending = end($pendingRuns);

                if ($lastPending > $seedTime) {
                    $seedTime = $lastPending;
                }
            }

            if (null !== ($nextTime = $task->getTrigger()->getNextRunDate($seedTime))) {
                $this->heap->insert([$nextTime, $index, $task, true]);
            }
        }

        return $this->heap;
    }
}
