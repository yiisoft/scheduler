<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;
use Yiisoft\Scheduler\Event\FailureEvent;
use Yiisoft\Scheduler\Event\PostRunEvent;
use Yiisoft\Scheduler\Event\PreRunEvent;
use Yiisoft\Scheduler\Exception\LockTimeoutException;
use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\Exception\RuntimeException;
use Yiisoft\Scheduler\Generator\TaskGenerator;
use Yiisoft\Scheduler\Handler\TaskHandlerInterface;
use Yiisoft\Scheduler\Exception\InvalidWorkerEnvelopeException;
use Yiisoft\Scheduler\Exception\WorkerLaunchException;
use Yiisoft\Scheduler\Ledger\ExecutionOutcome;
use Yiisoft\Scheduler\Ledger\ExecutionPhase;
use Yiisoft\Scheduler\Ledger\ExecutionRecord;
use Yiisoft\Scheduler\Ledger\LaunchFact;
use Yiisoft\Scheduler\Ledger\LedgerCommandInterface;
use Yiisoft\Scheduler\Ledger\ProcessObservation;
use Yiisoft\Scheduler\Worker\Worker;
use Yiisoft\Scheduler\Worker\WorkerEnvelope;
use Yiisoft\Scheduler\Worker\WorkerHandle;
use Yiisoft\Scheduler\Worker\WorkerLauncher;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_slice;
use function array_map;
use function array_values;
use function count;
use function hrtime;
use function max;
use function min;
use function sprintf;
use function usleep;

/**
 * Runs the due tasks of one or more schedules.
 *
 * Use tick() for a single pass (e.g. from a system cron entry) or run() for a daemon loop.
 * The daemon loop sleeps until the next scheduled run instead of polling on a fixed interval
 * and, given a {@see WorkerLauncher} and a schedule with a ledger, starts a fresh worker process
 * per due task so tasks sharing a due time start together instead of blocking one another.
 *
 * A worker is a new PHP process, not a copy of this one: it builds its own application, opens
 * its own connections, and inherits nothing of the planner but standard output and error.
 */
final class Scheduler
{
    /**
     * How long a shutdown waits for the children to stop before it resorts to SIGKILL.
     */
    private const TERMINATION_TIMEOUT_SECONDS = 5;

    /**
     * How long a killed worker is waited for before it is given up on as uncollected.
     */
    private const KILL_WAIT_SECONDS = 1;

    /**
     * The longest the loop sleeps in one go while workers are still running. SIGCHLD does
     * not interrupt the sleep unless a handler is registered for it, so with a far-away next
     * run the loop has to come back by itself to collect the finished ones.
     */
    private const CHILD_POLL_SECONDS = 0.5;

    /** @var array<string, TaskGenerator> */
    private array $generators = [];
    private bool $shouldStop = false;
    /**
     * @var array<int, array{RecurringTask, TaskContext, WorkerHandle, ExecutionRecord}> Worker
     * process id to its task, its run, its handle and the record it was launched under.
     */
    private array $children = [];
    /**
     * @var list<WorkerHandle> Workers let go without an envelope, collected so that they do
     * not linger as zombies. Nothing is recorded about them: none of them ran anything.
     */
    private array $abandoned = [];
    /** @var array<string, true> The warnings given once per process, by what they are about. */
    private array $warned = [];
    private bool $terminating = false;
    /**
     * Whether run() is driving the ticks. A task failure is then only logged, not thrown:
     * thrown, it would end the loop and with it every other task of the schedule. Dropped by
     * terminateChildren(), the last thing run() does: a child failing while the loop is on its
     * way out is still the loop's to log, not something to throw at whoever stopped it.
     */
    private bool $looping = false;
    private readonly LoggerInterface $logger;

    /**
     * @param iterable<Schedule> $schedules The schedules to run.
     */
    public function __construct(
        iterable $schedules,
        private readonly TaskHandlerInterface $handler,
        private readonly ClockInterface $clock,
        private readonly ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
        private readonly ?WorkerLauncher $workers = null,
    ) {
        $this->logger = $logger ?? new NullLogger();

        foreach ($schedules as $schedule) {
            $name = $schedule->getName();

            // Schedules are addressed by name, in the checkpoint cache key as well, so two of
            // them sharing one would quietly discard a schedule and mix up their positions.
            if (array_key_exists($name, $this->generators)) {
                throw new LogicException(
                    sprintf('A schedule named "%s" is already registered in the scheduler.', $name),
                );
            }

            $this->generators[$name] = new TaskGenerator($schedule, $clock);
        }
    }

    /**
     * Runs every due task once and returns how many tasks ran.
     *
     * A task failure that no listener ignored does not stop the tick: the remaining due tasks
     * still run, and the first such failure is thrown once they did.
     *
     * @param bool $concurrent Start a fresh worker process per due task, so tasks due at the same
     * time run in parallel instead of blocking one another. Requires a {@see WorkerLauncher} and,
     * per schedule, a ledger: a worker runs only what the ledger says it holds. Without the
     * launcher the tasks run one after another, and so do the tasks of a schedule without a
     * ledger; either is logged once as a warning. A task failure then surfaces as a
     * RuntimeException when the worker is collected, and the PostRunEvent result is null
     * because the outcome cannot cross the process boundary. A task whose previous run is still
     * going is skipped rather than started a second time.
     * @param int|null $maxProcesses The most task processes to have running at once, null for
     * no limit. Once that many are running, the next due task waits for one of them to finish
     * instead of being started alongside them.
     */
    public function tick(bool $concurrent = false, ?int $maxProcesses = null): int
    {
        if ($concurrent && null === $this->workers) {
            $this->warnOnce(
                'launcher',
                'Running due tasks one after another: no worker command is configured to start them in processes of their own.',
            );
        }

        if (!$concurrent || null === $this->workers) {
            $count = 0;
            $failure = null;

            // A failing task must not take the rest of the tick with it: thrown from here, the
            // error would leave its own run unrecorded and the tasks behind it not started, so
            // a process started anew for every tick would retry that one task forever and never
            // get to the others. Collect the first failure and report it once all of them ran.
            foreach ($this->generators as $generator) {
                try {
                    foreach ($generator->getTasks() as $context => $task) {
                        ++$count;

                        try {
                            $status = $this->runTask($task, $context);
                        } catch (Throwable $error) {
                            $status = TaskStatus::Failed;
                            $failure = $this->firstFailure($failure, $error);
                        }

                        // Recorded after the run, so a checkpoint that cannot be written is
                        // reported behind the task's own failure rather than instead of it.
                        try {
                            $this->resolve($context, $status);
                        } catch (Throwable $error) {
                            $failure = $this->firstFailure($failure, $error);
                        }
                    }
                } catch (Throwable $error) {
                    // The schedule itself failed, e.g. its checkpoint could not be persisted.
                    // A task failure collected before it stays the one thrown.
                    $failure = $this->firstFailure($failure, $error);
                }
            }

            if (null !== $failure) {
                throw $failure;
            }

            return $count;
        }

        $due = [];
        $failure = null;

        // As above, a schedule that fails keeps neither the other schedules nor its own runs
        // emitted so far from being started.
        foreach ($this->generators as $generator) {
            try {
                foreach ($generator->getTasks() as $context => $task) {
                    $due[] = [$task, $context];
                }
            } catch (Throwable $error) {
                $failure = $this->firstFailure($failure, $error);
            }
        }

        // Draining the generators claimed every one of these runs, so a task that fails to start
        // must not abort the ones behind it: their claims would be left with nobody to resolve
        // them. A stop is different — there the runs nobody got to are given back above.
        foreach ($due as $index => [$task, $context]) {
            try {
                if (!$this->awaitFreeSlot($maxProcesses, $failure)) {
                    $pending = array_slice($due, $index);

                    $this->logger->warning(
                        'Stopping, {count} due task(s) of this tick are given back to the schedule.',
                        ['count' => count($pending)],
                    );

                    foreach ($pending as [, $unstarted]) {
                        try {
                            $this->release($unstarted);
                        } catch (Throwable $error) {
                            $failure = $this->firstFailure($failure, $error);
                        }
                    }

                    break;
                }

                // The claim was made as the generator was drained; the wait above must not
                // count against the window that decides when another process may take the run.
                // A wait that outlasted the claim is also how the run stops being this
                // process's to start, and starting it then would be the second time it ran.
                if (!$this->markStarted($context)) {
                    $this->logger->warning(
                        'Task {task} of schedule {schedule} was taken over while it waited for a'
                        . ' process slot, so it is not started here.',
                        ['task' => $context->taskId, 'schedule' => $context->scheduleName],
                    );

                    continue;
                }

                $this->startTask($task, $context, $failure);
            } catch (Throwable $error) {
                $failure = $this->firstFailure($failure, $error);
            }
        }

        if (null !== $failure) {
            throw $failure;
        }

        return count($due);
    }

    /**
     * The soonest pending run across all schedules, if any.
     */
    public function nextRunDate(): ?DateTimeImmutable
    {
        $next = null;

        foreach ($this->generators as $generator) {
            $date = $generator->getNextRunDate();

            if (null !== $date && (null === $next || $date < $next)) {
                $next = $date;
            }
        }

        return $next;
    }

    /**
     * Runs the scheduler loop until stop() is called (e.g. from a signal handler).
     *
     * A stop() requested before the loop starts, by a signal handler registered ahead of it,
     * is honoured: the loop is not entered at all.
     *
     * Between ticks the loop sleeps until the soonest pending run instead of waking up on a
     * fixed interval, so an idle daemon costs a couple of syscalls per run instead of a full
     * schedule evaluation per second.
     *
     * A task failure does not end the loop. The failure event and the schedule's failure
     * listeners are told about it as usual and it is logged as an error, whether a listener
     * ignored it or not; the other tasks, running or due later, are not affected.
     *
     * @param float $sleepSeconds The fallback sleep when no task has a pending run.
     * @param bool $concurrent Start a worker process per due task (see tick()). Falls back to
     * sequential execution without a worker launcher, or for a schedule without a ledger.
     * @param int|null $maxProcesses The most task processes to have running at once (see
     * tick()), null for no limit.
     */
    public function run(float $sleepSeconds = 1.0, bool $concurrent = true, ?int $maxProcesses = null): void
    {
        $this->looping = true;
        $failure = null;

        try {
            while (!$this->shouldStop) {
                $this->tick($concurrent, $maxProcesses);

                // @phpstan-ignore if.alwaysFalse (The flag is flipped by stop(), from a signal handler.)
                if ($this->shouldStop) {
                    break;
                }

                $sleep = $this->computeSleep($sleepSeconds);

                if ($sleep > 0) {
                    $this->sleep($sleep);
                }

                $this->reapChildren();
            }
        } catch (Throwable $error) {
            // Held rather than thrown: the children are stopped first, and a failure of that
            // must not take the place of this one.
            $failure = $error;
        } finally {
            try {
                $this->terminateChildren();
            } catch (Throwable $error) {
                $failure = $this->firstFailure($failure, $error);
            } finally {
                // The stop request ends this run only; left in place it would keep every later
                // run() from entering the loop at all. Cleared last, so a second request
                // arriving while the children are being stopped is spent on this run too.
                $this->shouldStop = false;
            }
        }

        if (null !== $failure) {
            throw $failure;
        }
    }

    /**
     * Asks run() to return: the one in progress, or else the next one to be called.
     */
    public function stop(): void
    {
        $this->shouldStop = true;
    }

    /**
     * Collects the outcome of every finished worker, dispatching its post-run or failure event.
     * Safe to call from a SIGCHLD handler.
     *
     * Outside of run(), a failure that no listener ignored is thrown once the whole batch is
     * collected, so one broken task neither kills its siblings nor goes silently unnoticed.
     * Inside of run() nothing is thrown for it; it is logged as an error instead, the way an
     * ignored failure is everywhere. A listener may still throw, though, and called from a
     * signal handler that lands wherever the main loop happens to be, so the handler should
     * catch it and let the loop finish instead of unwinding it from there.
     */
    public function reapChildren(): void
    {
        $this->abandoned = array_values(array_filter(
            $this->abandoned,
            static fn(WorkerHandle $handle): bool => null === $handle->poll(),
        ));

        if ([] === $this->children || $this->terminating) {
            return;
        }

        $failure = null;

        foreach (array_keys($this->children) as $pid) {
            // A SIGCHLD handler may have re-entered this method and taken the entry already.
            if (!array_key_exists($pid, $this->children)) {
                continue;
            }

            [$task, $context, $handle, $execution] = $this->children[$pid];
            $observation = $handle->poll();

            if (null === $observation || !array_key_exists($pid, $this->children)) {
                continue;
            }

            unset($this->children[$pid]);

            try {
                $this->handleWorkerExit($task, $context, $execution, $observation, $pid);
            } catch (Throwable $error) {
                $failure = $this->firstFailure($failure, $error);
            }
        }

        if (null !== $failure) {
            throw $failure;
        }
    }

    /**
     * Runs the execution an envelope names, in this process, as a worker of these schedules.
     *
     * For an application whose worker entrypoint builds a scheduler anyway, such as a console
     * command. One that wants nothing built before the ledger has agreed uses {@see Worker}
     * directly, with factories for the schedule and the handler.
     *
     * @return int One of the {@see Worker} `EXIT_*` codes.
     */
    public function work(WorkerEnvelope $envelope): int
    {
        $generator = $this->generators[$envelope->identity->source] ?? null;
        $ledger = $generator?->getSchedule()->getLedger();

        if (null === $generator || null === $ledger) {
            $this->logger->warning(
                'Worker for task {task} of schedule {schedule} refused: no schedule of that name keeps a ledger here.',
                ['task' => $envelope->identity->taskId, 'schedule' => $envelope->identity->source],
            );

            return Worker::EXIT_CONFIGURATION_CHANGED;
        }

        return (new Worker($ledger, $this->clock, $this->logger))->run(
            $envelope,
            static fn(): Schedule => $generator->getSchedule(),
            fn(): TaskHandlerInterface => $this->handler,
        );
    }

    public function hasRunningChildren(): bool
    {
        return [] !== $this->children;
    }

    /**
     * @return Schedule[]
     */
    public function getSchedules(): array
    {
        return array_map(
            static fn(TaskGenerator $generator): Schedule => $generator->getSchedule(),
            $this->generators,
        );
    }

    /**
     * How long the loop may idle before the next tick: the time to the soonest pending run,
     * or the configured fallback when no schedule reports one.
     */
    private function computeSleep(float $fallback): float
    {
        $next = $this->nextRunDate();

        if (null === $next) {
            return $fallback;
        }

        return max(
            0.0,
            (float) $next->format('U.u') - (float) $this->clock->now()->format('U.u'),
        );
    }

    /**
     * Sleeps until the deadline, waking up early when a signal (a stop request or a finished
     * child, when a SIGCHLD handler is registered) interrupts the sleep.
     */
    private function sleep(float $seconds): void
    {
        $deadline = hrtime(true) + (int) ($seconds * 1_000_000_000);

        while (!$this->shouldStop) {
            $remaining = ($deadline - hrtime(true)) / 1_000_000_000;

            if ($remaining <= 0) {
                break;
            }

            // Without a SIGCHLD handler the signal is ignored and does not interrupt the
            // sleep, so a long idle stretch would leave finished tasks unreaped - and their
            // events undispatched - for its whole length.
            if ([] !== $this->children) {
                $remaining = min($remaining, self::CHILD_POLL_SECONDS);
            }

            self::waitFor($remaining);

            $this->reapChildren();
        }
    }

    /**
     * Sleeps for the given seconds, returning early when a signal interrupts the wait.
     *
     * usleep() is interrupted by a signal just like time_nanosleep(), and unlike it is
     * available everywhere: time_nanosleep() is only compiled in where nanosleep() is, which
     * leaves out Windows. Microsecond resolution is finer than any schedule needs.
     */
    private static function waitFor(float $seconds): void
    {
        $microseconds = (int) ($seconds * 1_000_000);

        // A remainder below a microsecond is not worth the syscall; the caller's deadline
        // check ends the wait right after this anyway.
        if ($microseconds < 1) {
            return;
        }

        usleep($microseconds);
    }

    /**
     * Keeps the first failure of a batch as the one to throw once it is through. A later one
     * cannot be thrown along with it, so it is logged: dropped, it would reach nobody but the
     * failure listeners, and an error of a schedule itself would not even reach them.
     *
     * A logger that fails at that is swallowed rather than thrown. This is called from the
     * loops that stop and collect the children, and a throw here would end one of them with
     * a child still running and nobody to reap it - and would report the destination of the
     * log in place of the failure being kept, which is the one worth reporting.
     */
    private function firstFailure(?Throwable $first, Throwable $error): Throwable
    {
        if (null === $first) {
            return $error;
        }

        try {
            $this->logger->error(
                'A failure is not rethrown because an earlier one is: {error}',
                ['error' => $error->getMessage(), 'exception' => $error],
            );
        } catch (Throwable) {
            // Nowhere left to say so: the log is where a failure goes once it cannot be thrown.
        }

        return $first;
    }

    /** Runs the task and reports what became of it, leaving the caller to record it. */
    private function runTask(RecurringTask $task, TaskContext $context): TaskStatus
    {
        if (!$this->beforeRun($task, $context)) {
            return TaskStatus::Cancelled;
        }

        return $this->executeTask($task, $context);
    }

    /** Records what became of a claimed run with the schedule it belongs to. */
    private function resolve(TaskContext $context, TaskStatus $status, ?int $childPid = null): void
    {
        $this->record(
            fn() => $this->generators[$context->scheduleName]->resolve($context, $status, $childPid),
            $context,
            'record what became of',
        );
    }

    /** Gives a claimed run that was never started back to the schedule, leaving it due. */
    private function release(TaskContext $context): void
    {
        $this->record(
            fn() => $this->generators[$context->scheduleName]->release($context),
            $context,
            'give back',
        );
    }

    /** Whether the run is still this process's to start. */
    private function markStarted(TaskContext $context): bool
    {
        // Null where the lock could not be taken: nothing durable says the run is still this
        // process's, so it is not started here.
        return true === $this->record(
            fn(): bool => $this->generators[$context->scheduleName]->markStarted($context),
            $context,
            'start',
        );
    }

    /** Hands the claim of a run over to the worker process that is executing it. */
    private function assignChildOwner(TaskContext $context, int $pid): void
    {
        $this->record(
            fn() => $this->generators[$context->scheduleName]->assignChildOwner($context, $pid),
            $context,
            'assign the child owner of',
        );
    }

    /**
     * Writes something about a run to the checkpoint, and keeps a daemon running when the
     * schedule lock cannot be taken in time to do it.
     *
     * Another process holding the lock is ordinary on a shared schedule, and on the sequential
     * path it holds it for as long as its slowest task takes. Letting that end the loop would
     * stop a whole schedule over a run of a task somewhere else, so the write is dropped and
     * the run stays claimed, to be picked up by whoever reaches it once the lock is free or its
     * window runs out. A single `tick()` has no loop to keep alive and the failure goes to its
     * caller.
     *
     * @template T
     *
     * @param callable(): T $write
     *
     * @return T|null
     */
    private function record(callable $write, TaskContext $context, string $what): mixed
    {
        try {
            return $write();
        } catch (LockTimeoutException $exception) {
            if (!$this->looping) {
                throw $exception;
            }

            $this->logger->error(
                'Unable to {what} the run of task {task} of schedule {schedule}: {message} The run'
                . ' stays claimed until the lock is free or its reclaim window runs out.',
                [
                    'what' => $what,
                    'task' => $context->taskId,
                    'schedule' => $context->scheduleName,
                    'message' => $exception->getMessage(),
                ],
            );

            return null;
        }
    }

    /**
     * Dispatches the pre-run event and the schedule's before listeners.
     *
     * Checked before the listeners run: a cancelled run has no after/onFailure counterpart,
     * so whatever a before listener opens here would never be closed.
     */
    private function beforeRun(RecurringTask $task, TaskContext $context): bool
    {
        $schedule = $this->generators[$context->scheduleName]->getSchedule();

        $preEvent = new PreRunEvent($context, $task);
        $this->dispatcher?->dispatch($preEvent);

        if ($preEvent->isCancelled()) {
            $this->logger->info('Task {id} of schedule {schedule} was cancelled.', ['id' => $context->taskId, 'schedule' => $context->scheduleName]);

            return false;
        }

        foreach ($schedule->getBeforeListeners() as $listener) {
            $listener($context, $task);
        }

        return true;
    }

    private function executeTask(RecurringTask $task, TaskContext $context): TaskStatus
    {
        $schedule = $this->generators[$context->scheduleName]->getSchedule();

        try {
            $result = $this->handler->handle($task->getTask(), $context);
        } catch (Throwable $error) {
            $failureEvent = new FailureEvent($context, $task, $error);
            $this->dispatcher?->dispatch($failureEvent);
            foreach ($schedule->getFailureListeners() as $listener) {
                $listener($context, $task, $error);
            }

            if (!$failureEvent->isIgnored() && !$this->looping) {
                throw $error;
            }

            $this->logger->error(
                'Task {id} of schedule {schedule} failed: {error}',
                ['id' => $context->taskId, 'schedule' => $context->scheduleName, 'error' => $error->getMessage()],
            );

            return TaskStatus::Failed;
        }

        $this->dispatcher?->dispatch(new PostRunEvent($context, $task, $result));
        foreach ($schedule->getAfterListeners() as $listener) {
            $listener($context, $task, $result);
        }

        return TaskStatus::Done;
    }

    /**
     * Starts a claimed run in a worker of its own, or runs it here where it cannot have one.
     *
     * The pre-run event and the before listeners run in the planner, so cancellation never
     * pays for a process; the post-run and failure events are dispatched back in the planner
     * when the worker is collected.
     */
    private function startTask(RecurringTask $task, TaskContext $context, ?Throwable &$failure): void
    {
        $generator = $this->generators[$context->scheduleName];
        $ledger = $generator->getSchedule()->getLedger();
        $execution = $generator->execution($context);

        // A worker runs only what the ledger says it holds, so a schedule without one has no
        // worker to give its runs to.
        if (null === $ledger || null === $execution) {
            $this->warnOnce(
                'ledger:' . $context->scheduleName,
                sprintf(
                    'Running the tasks of schedule "%s" one after another: a worker process needs a ledger to'
                    . ' check its run against, and the schedule has none.',
                    $context->scheduleName,
                ),
            );

            try {
                $status = $this->runTask($task, $context);
            } catch (Throwable $error) {
                $status = TaskStatus::Failed;
                $failure = $this->firstFailure($failure, $error);
            }

            $this->resolve($context, $status);

            return;
        }

        $identity = $execution->identity;

        // One process per task at a time: a task that takes longer than its own interval
        // would otherwise pile up a process per due time and never catch up.
        if ($this->hasRunningChild($context)) {
            $this->logger->warning(
                'Task {id} of schedule {schedule} is still running, skipping this run.',
                ['id' => $context->taskId, 'schedule' => $context->scheduleName],
            );

            $this->decline($ledger, $execution, ExecutionOutcome::Skipped);
            $this->resolve($context, TaskStatus::Skipped);

            return;
        }

        try {
            // Checked before anything is claimed or started: an identity the envelope cannot
            // carry would be refused by every worker, every time.
            WorkerEnvelope::forRecord($execution);
        } catch (InvalidWorkerEnvelopeException $error) {
            $this->decline($ledger, $execution, ExecutionOutcome::Cancelled);
            $this->resolve($context, TaskStatus::Failed);
            $this->reportFailure($task, $context, $error);

            return;
        }

        // Claimed before the listeners run, so that a run another planner holds never reaches
        // a before listener whose after or failure counterpart would then never be called.
        $claim = $ledger->claim($identity, $execution->authority, $this->clock->now());

        if (!$claim->isAccepted()) {
            // Another planner holds it, or holds a later attempt at it: it is that one's to run.
            $this->logger->warning(
                'Task {id} of schedule {schedule} is not started here: the ledger refused the claim ({status}).',
                ['id' => $context->taskId, 'schedule' => $context->scheduleName, 'status' => $claim->status->name],
            );

            $this->resolve($context, TaskStatus::Skipped);

            return;
        }

        if (!$this->beforeRun($task, $context)) {
            $ledger->recordOutcome($identity, $execution->authority, ExecutionOutcome::Cancelled, $this->clock->now());
            $this->resolve($context, TaskStatus::Cancelled);

            return;
        }

        try {
            $handle = ($this->workers ?? throw new WorkerLaunchException('No worker launcher is configured.'))->launch();
        } catch (WorkerLaunchException $error) {
            // The checkpoint is resolved whatever the ledger says, so the run is not left
            // claimed by a planner that is very much alive and will never come back to it.
            try {
                // Nothing started, and that is proven: the next attempt repeats nothing.
                $ledger->recordLaunch($identity, $execution->authority, LaunchFact::ProvenNotStarted, null, $this->clock->now());
            } catch (Throwable $ledgerError) {
                $failure = $this->firstFailure($failure, $ledgerError);
            }

            $this->resolve($context, TaskStatus::Failed);
            $this->reportFailure($task, $context, $error);

            return;
        }

        try {
            $launch = $ledger->recordLaunch(
                $identity,
                $execution->authority,
                LaunchFact::Started,
                $handle->description,
                $this->clock->now(),
            );
        } catch (Throwable $error) {
            $launch = null;
            $failure = $this->firstFailure($failure, $error);
        }

        if (null === $launch || !$launch->isAccepted() || null === $launch->record) {
            // Not recorded, so the worker would find nothing to agree with: let it go before it
            // builds anything. The run is resolved as failed in the checkpoint rather than left
            // claimed by this planner for the whole reclaim window; the ledger record, claimed
            // and with no launch on it, is recovery's to decide.
            $handle->abandon();
            $this->abandoned[] = $handle;

            $this->logger->error(
                'The worker of task {id} of schedule {schedule} was let go: its launch could not be recorded.',
                ['id' => $context->taskId, 'schedule' => $context->scheduleName],
            );

            $this->resolve($context, TaskStatus::Failed);

            return;
        }

        $this->children[$handle->pid] = [$task, $context, $handle, $launch->record];

        // A worker that is gone before it read its envelope is collected like any other: the
        // ledger has its launch, and it ends without an outcome.
        $handle->send(WorkerEnvelope::forRecord($launch->record));

        try {
            $this->assignChildOwner($context, $handle->pid);
        } catch (Throwable $error) {
            $failure = $this->firstFailure($failure, $error);
        }
    }

    /**
     * Waits until fewer than $maxProcesses children are running, collecting the finished ones
     * while it waits, so a burst of due tasks cannot outgrow the limit.
     *
     * @return bool Whether there is room now; false when a stop was requested while waiting.
     */
    private function awaitFreeSlot(?int $maxProcesses, ?Throwable &$failure): bool
    {
        if (null === $maxProcesses || $maxProcesses < 1) {
            return true;
        }

        while (count($this->children) >= $maxProcesses) {
            if ($this->shouldStop) {
                return false;
            }

            try {
                $this->reapChildren();
            } catch (Throwable $error) {
                $failure = $this->firstFailure($failure, $error);
            }

            if (count($this->children) >= $maxProcesses) {
                usleep(10_000);
            }
        }

        return true;
    }

    /**
     * Whether a child started for this very task is still running.
     */
    private function hasRunningChild(TaskContext $context): bool
    {
        foreach ($this->children as [, $running]) {
            if ($running->scheduleName === $context->scheduleName && $running->taskId === $context->taskId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Records that a run was not started here, where the record is one this planner just
     * admitted and nothing has claimed yet.
     *
     * A record already claimed or launched is another attempt's, possibly a worker of this
     * very planner still making the run: an outcome written over it would stand, and the
     * worker's own would be refused.
     */
    private function decline(
        LedgerCommandInterface $ledger,
        ExecutionRecord $execution,
        ExecutionOutcome $outcome,
    ): void {
        if (ExecutionPhase::Admitted !== $execution->phase) {
            return;
        }

        $ledger->recordOutcome($execution->identity, $execution->authority, $outcome, $this->clock->now());
    }

    /**
     * Turns what a worker left behind into the same events an inline run would have produced.
     *
     * The outcome is the one the worker recorded in the ledger. Its exit status is evidence
     * that it stopped and of nothing else, so a worker that ended without recording an outcome
     * is a failure here whatever it exited with, and its record stays without one.
     */
    private function handleWorkerExit(
        RecurringTask $task,
        TaskContext $context,
        ExecutionRecord $execution,
        ProcessObservation $observation,
        int $pid,
    ): void {
        $schedule = $this->generators[$context->scheduleName]->getSchedule();
        $failure = null;

        try {
            $outcome = $this->releaseWorker($schedule, $execution, $observation);
        } catch (Throwable $error) {
            $outcome = null;
            $failure = $error;
        }

        if (ExecutionOutcome::Done === $outcome) {
            try {
                $this->resolve($context, TaskStatus::Done, $pid);
            } catch (Throwable $error) {
                $failure = $this->firstFailure($failure, $error);
            }

            try {
                // The result cannot cross the process boundary, so listeners see null here.
                $this->dispatcher?->dispatch(new PostRunEvent($context, $task, null));
                foreach ($schedule->getAfterListeners() as $listener) {
                    $listener($context, $task, null);
                }
            } catch (Throwable $error) {
                $failure = $this->firstFailure($failure, $error);
            }

            if (null !== $failure) {
                throw $failure;
            }

            return;
        }

        try {
            $this->resolve($context, TaskStatus::Failed, $pid);
        } catch (Throwable $error) {
            $failure = $this->firstFailure($failure, $error);
        }

        $this->reportFailure($task, $context, new RuntimeException(self::describeExit($outcome, $observation)), $failure);
    }

    /**
     * Gives up the worker's process in the ledger and reads back what the work came to.
     */
    private function releaseWorker(Schedule $schedule, ExecutionRecord $execution, ProcessObservation $observation): ?ExecutionOutcome
    {
        $ledger = $schedule->getLedger();

        if (null === $ledger) {
            return null;
        }

        $ledger->releaseProcess($execution->identity, $execution->authority, $observation, $this->clock->now());

        return $ledger->find($execution->identity)?->outcome;
    }

    private static function describeExit(?ExecutionOutcome $outcome, ProcessObservation $observation): string
    {
        $how = match (true) {
            null !== $observation->signal => sprintf('was terminated by signal %d', $observation->signal),
            null !== $observation->exitCode => sprintf('exited with code %d', $observation->exitCode),
            default => 'ended',
        };

        if (null !== $outcome) {
            return sprintf('The task finished as "%s" in its worker process, which %s.', $outcome->value, $how);
        }

        $why = match ($observation->exitCode) {
            Worker::EXIT_INVALID_ENVELOPE => ' It could not read its envelope.',
            Worker::EXIT_REJECTED => ' The ledger did not hold its run as launched in that process. A worker command'
                . ' that starts PHP through a wrapper that forks rather than execs, such as a shell script'
                . ' without exec, runs the worker in a process other than the one launched, and is refused'
                . ' for every run.',
            Worker::EXIT_CONFIGURATION_CHANGED => ' The configuration it loaded is not the revision its run was admitted under.',
            default => '',
        };

        return sprintf('The worker process %s without recording an outcome.%s', $how, $why);
    }

    /**
     * Tells the failure event and listeners about a run that failed, and throws it unless one
     * of them ignored it or the loop is running.
     */
    private function reportFailure(RecurringTask $task, TaskContext $context, Throwable $error, ?Throwable $failure = null): void
    {
        $schedule = $this->generators[$context->scheduleName]->getSchedule();

        $failureEvent = new FailureEvent($context, $task, $error);
        $this->dispatcher?->dispatch($failureEvent);
        foreach ($schedule->getFailureListeners() as $listener) {
            $listener($context, $task, $error);
        }

        if (!$failureEvent->isIgnored() && !$this->looping) {
            if (null !== $failure) {
                $this->firstFailure($error, $failure);
            }

            throw $error;
        }

        $this->logger->error(
            'Task {id} of schedule {schedule} failed: {error}',
            ['id' => $context->taskId, 'schedule' => $context->scheduleName, 'error' => $error->getMessage()],
        );

        if (null !== $failure) {
            throw $failure;
        }
    }

    /** Logs a warning the first time it applies, and not again for the life of this object. */
    private function warnOnce(string $key, string $message): void
    {
        if (isset($this->warned[$key])) {
            return;
        }

        $this->warned[$key] = true;
        $this->logger->warning($message);
    }

    /**
     * On the way out, asks the still-running children to stop and waits for them briefly, so
     * a reload or deploy does not strand task processes. Their outcomes are not turned into
     * events: a shutdown is not a task failure.
     */
    private function terminateChildren(): void
    {
        if ([] === $this->children && [] === $this->abandoned) {
            $this->looping = false;

            return;
        }

        // From here on these children are ours to collect, so a SIGCHLD handler must not
        // dispatch a failure for one this method is in the middle of stopping. The flag is
        // dropped again on the way out: run() may well be entered a second time.
        $this->terminating = true;

        try {
            $this->stopChildren();
        } finally {
            $this->terminating = false;
            $this->looping = false;
        }
    }

    /**
     * Records what became of a worker collected during shutdown, and forgets it.
     *
     * A claim outlives the process that holds it, so a run left claimed here is handed out
     * again by the next scheduler and its task runs a second time — including one that had
     * finished its work and was only signalled on the way out. No event is dispatched: a
     * shutdown is not a task failure, which is what the caller's documentation says. A worker
     * that could not be collected leaves the run claimed and its process held in the ledger,
     * because nothing was learned about it.
     *
     * A failure to record is handed back rather than thrown: every other worker still has to be
     * stopped and collected, and one that cannot be written about would otherwise leave the
     * ones behind it running with nobody to collect them. The run it belongs to stays claimed
     * until its reclaim window runs out, which is what an unrecorded outcome always means.
     *
     * @param Throwable|null $failure The failure of an earlier worker, if any.
     *
     * @return Throwable|null The one to report once the shutdown is through.
     */
    private function resolveStoppedChild(
        int $pid,
        TaskContext $context,
        ExecutionRecord $execution,
        ?ProcessObservation $observation,
        ?Throwable $failure,
    ): ?Throwable {
        if (null === $observation) {
            return $failure;
        }

        try {
            $outcome = $this->releaseWorker(
                $this->generators[$context->scheduleName]->getSchedule(),
                $execution,
                $observation,
            );

            $this->resolve($context, ExecutionOutcome::Done === $outcome ? TaskStatus::Done : TaskStatus::Failed, $pid);
        } catch (Throwable $error) {
            return $this->firstFailure($failure, $error);
        }

        return $failure;
    }

    /**
     * The shutdown itself: SIGTERM, a grace period, then SIGKILL for whatever is left.
     */
    private function stopChildren(): void
    {
        foreach ($this->children as [, , $handle]) {
            $handle->terminate();
        }

        $deadline = hrtime(true) + self::TERMINATION_TIMEOUT_SECONDS * 1_000_000_000;
        /** @var list<array{int, TaskContext, ExecutionRecord, ProcessObservation|null}> $collected */
        $collected = [];

        while (true) {
            foreach ($this->children as $pid => [, $context, $handle, $execution]) {
                $observation = $handle->poll();

                if (null !== $observation) {
                    unset($this->children[$pid]);
                    $collected[] = [$pid, $context, $execution, $observation];
                }
            }

            if ([] === $this->children) {
                break;
            }

            if (hrtime(true) >= $deadline) {
                foreach ($this->children as [, , $handle]) {
                    $handle->kill();
                }

                $killed = hrtime(true) + self::KILL_WAIT_SECONDS * 1_000_000_000;

                foreach ($this->children as $pid => [, $context, $handle, $execution]) {
                    while (null === ($observation = $handle->poll()) && hrtime(true) < $killed) {
                        usleep(10_000);
                    }

                    unset($this->children[$pid]);
                    $collected[] = [$pid, $context, $execution, $observation];
                }

                break;
            }

            usleep(10_000);
        }

        foreach ($this->abandoned as $handle) {
            $handle->kill();
        }

        $killed = hrtime(true) + self::KILL_WAIT_SECONDS * 1_000_000_000;

        foreach ($this->abandoned as $handle) {
            while (null === $handle->poll() && hrtime(true) < $killed) {
                usleep(10_000);
            }
        }

        $this->abandoned = [];

        // Every worker is stopped and collected before any outcome is written, so a slow or
        // contested schedule lock cannot eat into the SIGTERM grace window or delay SIGKILL.
        $failure = null;

        foreach ($collected as [$pid, $context, $execution, $observation]) {
            $failure = $this->resolveStoppedChild($pid, $context, $execution, $observation, $failure);
        }

        if (null !== $failure) {
            throw $failure;
        }
    }
}
