<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Generator;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\Lock\FileLock;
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
    /**
     * How many occurrences of one task a single tick walks before it leaves the rest for the
     * next one.
     *
     * A trigger that implements `TriggerRangeInterface` can be asked for a bounded part of its
     * sequence, but one that implements `TriggerInterface` alone can only be walked a date at
     * a time, and the walk is what a long gap makes expensive: a task due every minute
     * whose last run was a year ago is a year of `getNextRunDate()` calls before the first one
     * is emitted. Stopping at a bound makes a tick finish; nothing is lost, because the next
     * tick seeds from the checkpoint and carries on where this one stopped.
     *
     * A week of a minute task fits, so an ordinary outage drains in one tick.
     */
    private const MAX_MISSED_RUNS_PER_TICK = 10_000;

    private ?TriggerHeap $heap = null;
    private int $heapRevision = -1;
    private readonly Checkpoint $checkpoint;
    private readonly ScheduleOwnership $ownership;
    private bool $owned = false;
    private bool $fenced = false;
    /** @var array{reclaimable: int, live: int, unknown: int, otherRevision: int}|null */
    private ?array $foundOnTakeover = null;
    /** @var array<string, int> Task id to insertion index, ordering the runs of a shared due time. */
    private array $indices = [];
    /** @var array<string, string> Task id to the description of the task, for the revision. */
    private array $descriptions = [];
    /** @var array<string, string> Task id to the revision worked out from its description. */
    private array $taskRevisions = [];

    public function __construct(
        private readonly Schedule $schedule,
        private readonly ClockInterface $clock,
    ) {
        $lock = $schedule->getLock();

        // Who is planning a schedule is settled by a read and a write of its state, which only
        // a lock makes one step. A schedule with a state and no lock of its own is given one
        // that holds between the processes of this host, which is as far as the ownership of a
        // schedule goes anyway. Named after the schedule alone, because a state has no name to
        // add: two applications of one host that keep states of their own under one schedule
        // name take turns at this lock, and are told apart by a lock() of their own.
        if (null === $lock && $schedule->isStateful()) {
            $lock = FileLock::inTemporaryDirectory(ScheduleOwnership::keyFor($schedule->getName()));
        }

        $this->checkpoint = new Checkpoint($schedule->getName(), $schedule->getState(), $lock);
        $this->ownership = new ScheduleOwnership($schedule->getName(), $schedule->getState(), $lock);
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

        // The lock first, and who is planning asked under it: every run claimed below is then
        // claimed with the schedule still this process's, because taking a schedule over needs
        // the same lock.
        if ($this->fenced || !$this->checkpoint->acquire($this->taskIds(), $this->taskRevisions())) {
            return;
        }

        $planning = $this->owned;

        try {
            if (!$this->ownLocked($now)) {
                return;
            }

            // Taken on by this tick, so whatever is claimed was claimed by the process before
            // this one. Read while the lock is held and before any of it is handed out again.
            if (!$planning && $this->schedule->isStateful()) {
                $this->foundOnTakeover = $this->checkpoint->unresolvedClaims($now, $this->schedule->getReclaimAfter());
            }

            $heap = $this->heap();
            /** @var array<string, int> $walked How far this tick has gone into each backlog. */
            $walked = [];

            while (!$heap->isEmpty() && $heap->top()[0] <= $now) {
                $entry = $heap->extract();
                [$time, $index, $task, $advance] = $entry;

                $yield = true;
                $nextTime = $task->getTrigger()->getNextRunDate($time);
                $walked[$task->getId()] = ($walked[$task->getId()] ?? 0) + 1;

                if (null !== $nextTime) {
                    if ($nextTime <= $time) {
                        throw new LogicException('A trigger must return a date strictly after the given one.');
                    }

                    if ($advance) {
                        if ($walked[$task->getId()] < self::MAX_MISSED_RUNS_PER_TICK) {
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

                    if ($nextTime <= $now && $this->schedule->shouldProcessOnlyLastMissedRun()) {
                        // A newer missed run exists; only the latest one fires.
                        $yield = false;
                    }
                } elseif (!$advance && !$heap->isEmpty() && $heap->top()[0] <= $now && $heap->top()[2] === $task && $this->schedule->shouldProcessOnlyLastMissedRun()) {
                    $yield = false;
                }

                if (!$yield) {
                    $this->checkpoint->write($task->getId(), $time, TaskStatus::Skipped);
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
     * driving the schedule, so there is nothing here to wake up for. The same where another
     * process is planning the schedule.
     *
     * Asking is not planning. A process that is not planning the schedule already takes it on
     * to answer and hands it back before the schedule lock is let go, so the answer is worked
     * out as any other is and no other process ever finds the schedule held over a question.
     */
    public function getNextRunDate(): ?DateTimeImmutable
    {
        if ($this->fenced || !$this->checkpoint->acquire($this->taskIds(), $this->taskRevisions())) {
            return null;
        }

        $planning = $this->owned;

        try {
            if (!$this->ownLocked($this->clock->now())) {
                return null;
            }

            $heap = $this->heap();
            $next = $heap->isEmpty() ? null : $heap->top()[0];
            $reclaim = $this->checkpoint->nextReclaimDate($this->clock->now(), $this->schedule->getReclaimAfter());

            if (null === $reclaim) {
                return $next;
            }

            return null === $next || $reclaim < $next ? $reclaim : $next;
        } finally {
            try {
                if (!$planning && $this->owned) {
                    $this->ownership->whileLocked(fn() => $this->disown());
                }
            } finally {
                $this->checkpoint->release();
            }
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
     * A run claimed as the generator was drained may wait for a process slot, and the schedule
     * can change hands or change under this process while it waits. Whether it is still this
     * process's to plan is asked again here, under the lock the claim is then written under, so
     * there is no moment between the answer and the start for another process to take the
     * schedule over in. A run of a schedule that is no longer this process's is given back
     * rather than started.
     *
     * @return bool Whether the run is still this process's to start.
     */
    public function markStarted(TaskContext $context): bool
    {
        return $this->checkpoint->exclusively(function () use ($context): bool {
            $now = $this->clock->now();

            if (!$this->ownLocked($now)) {
                $this->release($context);

                return false;
            }

            return $this->checkpoint->markStarted($context->taskId, $context->triggeredAt, $now);
        });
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
     * The claims this process found unresolved when a tick of it last took the schedule on,
     * counted as {@see Checkpoint::unresolvedClaims()} counts them, and null once told. Taking
     * a schedule over does not wait on any of them, so this is how what was found gets said.
     *
     * @return array{reclaimable: int, live: int, unknown: int, otherRevision: int}|null
     */
    public function claimsFoundOnTakeover(): ?array
    {
        $found = $this->foundOnTakeover;
        $this->foundOnTakeover = null;

        return $found;
    }

    /**
     * Hands the schedule back for the next process to plan. Called once this one is done with
     * it, after whatever it has recorded of the runs it handed out.
     */
    public function disown(): void
    {
        $this->ownership->release();
        $this->owned = false;
    }

    /**
     * When the process planning this schedule has to be heard from again, so a loop with
     * nothing due before then wakes up to say so. Null for a schedule this process is not
     * planning, and for one with no state to say it in.
     */
    public function renewOwnershipAt(): ?DateTimeImmutable
    {
        return $this->owned ? $this->ownership->renewAt($this->schedule->getReplaceOwnerAfter()) : null;
    }

    /**
     * Whether the schedule has changed under this process since it took it on. Nothing more is
     * planned once it has: what this process worked out came from a schedule the records no
     * longer belong to.
     */
    public function isFenced(): bool
    {
        return $this->fenced;
    }

    /**
     * Whether this schedule is this process's to plan, taking it on where it is free and
     * saying so where it is still held.
     *
     * Asked before anything is planned, admitted or taken back, so that a second process
     * started against one schedule plans nothing rather than every other tick of it. Asked by
     * a caller holding the schedule lock, which is what keeps the answer true for as long as
     * it is acted on.
     */
    private function ownLocked(DateTimeImmutable $now): bool
    {
        return $this->ownership->whileLocked(fn(): bool => $this->own($now));
    }

    private function own(DateTimeImmutable $now): bool
    {
        if ($this->fenced) {
            return false;
        }

        $revision = $this->scheduleRevision();
        $replaceAfter = $this->schedule->getReplaceOwnerAfter();

        $status = $this->owned
            ? $this->ownership->keep($revision, $now, $replaceAfter)
            : $this->ownership->acquire($revision, $now, $replaceAfter);

        $this->owned = OwnershipStatus::Held === $status;
        $this->fenced = OwnershipStatus::Fenced === $status;

        return $this->owned;
    }

    /**
     * What the owner takes the schedule on with, which is not the per-tick revision the
     * checkpoint counts.
     *
     * The revision the application gave the schedule, where it gave one. Otherwise the tasks
     * in the order they were added, each as its identifier and its description, and the
     * policies of the schedule that decide which runs are handed out and to whom. The
     * identifiers alone would not do: a task named with `withId()` keeps its identifier when
     * its trigger or the task to run changes, and a policy changes none of them.
     */
    private function scheduleRevision(): string
    {
        $revision = $this->schedule->getRevision();

        if (null !== $revision) {
            return ScheduleOwnership::revisionOf(['revision', $revision]);
        }

        $parts = [
            'tasks',
            $this->schedule->shouldProcessOnlyLastMissedRun() ? 'only-last-missed-run' : 'every-missed-run',
            $this->schedule->getReclaimAfter()->format('P%yY%mM%dDT%hH%iM%sS'),
            $this->schedule->getReplaceOwnerAfter()->format('P%yY%mM%dDT%hH%iM%sS'),
        ];

        foreach ($this->schedule->tasks() as $task) {
            $id = $task->getId();
            $parts[] = $id;
            // A task cannot be replaced under its identifier in a schedule, only added.
            $parts[] = $this->descriptions[$id] ??= $task->getDescription();
        }

        return ScheduleOwnership::revisionOf($parts);
    }

    /**
     * What each task is claimed under, by its identifier: the revision a claim of one of its
     * runs carries from then on.
     *
     * The revision the application gave the schedule, where it gave one: it has said that
     * what was built from another is not the same, whatever the tasks look like. Otherwise
     * the description of the task alone, and not the revision of the whole schedule, so that a
     * run left behind by a crash is still due after a deploy that added or removed some other
     * task, and is not after one that changed what this task runs or when.
     *
     * @return array<string, string>
     */
    private function taskRevisions(): array
    {
        if (!$this->schedule->isStateful()) {
            return [];
        }

        $revision = $this->schedule->getRevision();
        $revisions = [];

        foreach ($this->schedule->tasks() as $task) {
            $id = $task->getId();
            $revisions[$id] = null !== $revision
                ? ScheduleOwnership::revisionOf(['revision', $revision])
                : $this->taskRevisions[$id] ??= ScheduleOwnership::revisionOf([
                    'task',
                    $this->descriptions[$id] ??= $task->getDescription(),
                ]);
        }

        return $revisions;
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
