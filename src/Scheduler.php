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
use Yiisoft\Scheduler\Ledger\ExecutionAuthority;
use Yiisoft\Scheduler\Ledger\ExecutionPhase;
use Yiisoft\Scheduler\Ledger\LaunchDescription;
use Yiisoft\Scheduler\Ledger\ProcessObservation;
use Yiisoft\Scheduler\Ledger\TransitionResult;
use Yiisoft\Scheduler\Ledger\TransitionStatus;

use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_slice;
use function array_map;
use function cli_set_process_title;
use function count;
use function extension_loaded;
use function function_exists;
use function flush;
use function hrtime;
use function in_array;
use function is_executable;
use function max;
use function min;
use function ob_end_clean;
use function ob_get_level;
use function sprintf;
use function usleep;

use const SIGCHLD;
use const SIGINT;
use const SIGKILL;
use const SIGTERM;
use const SIG_BLOCK;
use const SIG_DFL;
use const SIG_UNBLOCK;
use const WNOHANG;
use const PHP_OS_FAMILY;

/**
 * Runs the due tasks of one or more schedules.
 *
 * Use tick() for a single pass (e.g. from a system cron entry) or run() for a daemon loop.
 * The daemon loop sleeps until the next scheduled run instead of polling on a fixed interval
 * and, when ext-pcntl is available, forks a child process per due task so tasks sharing a due
 * time start together instead of blocking one another.
 */
final class Scheduler
{
    /**
     * How long a shutdown waits for the children to stop before it resorts to SIGKILL.
     */
    private const TERMINATION_TIMEOUT_SECONDS = 5;

    /**
     * What a finished child hands the process image over to, so PHP's shutdown never runs on
     * the parent's resources. Required by POSIX to be at this path.
     */
    private const EXIT_SHELL = '/bin/sh';

    /**
     * The longest the loop sleeps in one go while children are still running. SIGCHLD does
     * not interrupt the sleep unless a handler is registered for it, so with a far-away next
     * run the loop has to come back by itself to collect the finished ones.
     */
    private const CHILD_POLL_SECONDS = 0.5;

    /**
     * How long a schedule that had to leave a run due is left alone by the loop before its
     * admission is tried again, in seconds, and the most that wait grows to as it doubles.
     *
     * A run left due is due at once, and a loop that slept until the next due run would not
     * sleep at all: it would read the ledger, give the run back and log that, as fast as it
     * could, for as long as somebody else holds the room.
     */
    private const ADMISSION_RETRY_SECONDS = 1;
    private const ADMISSION_RETRY_LIMIT_SECONDS = 30;

    /**
     * How many executions given back are remembered per schedule for a ledger read that still
     * shows them. Past this the oldest is forgotten, which is where a read that far behind
     * stops being something a tick can correct for.
     */
    private const RELEASED_KEPT = 1_000;

    /** @var array<string, TaskGenerator> */
    private array $generators = [];
    private bool $shouldStop = false;
    /** @var array<int, array{RecurringTask, TaskContext}> Child process id to its task and context. */
    private array $children = [];
    /** @var array<int, ExecutionAuthority> Child process id to the authority its run is held under. */
    private array $authorities = [];
    /**
     * @var array<int, LaunchDescription> Child process id to its launch as the ledger accepted
     * it, which is the process that child's run gives back. A child whose launch the ledger
     * did not accept has none, and holds nothing in the ledger to give back.
     */
    private array $launches = [];
    /** @var array<string, Admission> Schedule name to what it may start, for the tick at hand. */
    private array $admissions = [];
    /**
     * @var array<string, array<array-key, true>> Schedule name to the keys of the executions
     * whose process this planner gave back, kept until a read of the ledger stops showing them
     * as holding one.
     */
    private array $released = [];
    /**
     * @var array<string, array{DateTimeImmutable, int}> Schedule name to when the loop tries its
     * admission again after leaving a run due, and the seconds it waited to get there.
     */
    private array $retries = [];
    /** @var array<string, true> The schedules that left a run due in the tick at hand. */
    private array $deferred = [];
    /** Whether a child was collected whose schedule was waiting for room. */
    private bool $roomFreed = false;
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
     * @param bool $concurrent Fork a child process per due task, so tasks due at the same time
     * run in parallel instead of blocking one another. Requires ext-pcntl; without it the tasks
     * run one after another as before. A task failure then surfaces as a RuntimeException about
     * the child exit status when the child is reaped, and the PostRunEvent result is null
     * because the outcome cannot cross the process boundary. A task whose previous run this
     * planner can see still going is skipped rather than started a second time: a child of its
     * own, and for a schedule with a ledger an execution the ledger holds. Between planners
     * running at the same time that is best effort, as the capacity of a schedule is: each
     * decides one occurrence on what it read, and two reading at the same moment may each start
     * a different occurrence of the task.
     * @param int|null $maxProcesses The most task processes to have running at once, null for
     * no limit. Once that many are running, the next due task waits for one of them to finish
     * instead of being started alongside them.
     */
    public function tick(bool $concurrent = false, ?int $maxProcesses = null): int
    {
        // What the ledger holds is read once per tick and counted up from there, so a tick
        // starting ten runs does not ask ten times what is already running.
        $this->forgetCaughtUp();
        $this->admissions = [];
        $this->deferred = [];

        if (!$concurrent || !self::supportsForking()) {
            $count = 0;
            $failure = null;

            // A failing task must not take the rest of the tick with it: thrown from here, the
            // error would leave its own run unrecorded and the tasks behind it not started, so
            // a process started anew for every tick would retry that one task forever and never
            // get to the others. Collect the first failure and report it once all of them ran.
            foreach ($this->generators as $name => $generator) {
                if ($this->isBackingOff($name)) {
                    continue;
                }

                try {
                    foreach ($generator->getTasks() as $context => $task) {
                        $authority = null;

                        if (!$this->admit($task, $context, $authority, async: false)) {
                            continue;
                        }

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
                            $this->settle($context, $authority, $status);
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
        foreach ($this->generators as $name => $generator) {
            if ($this->isBackingOff($name)) {
                continue;
            }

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

                $authority = null;

                if (!$this->admit($task, $context, $authority, async: true)) {
                    continue;
                }

                $this->forkTask($task, $context, $authority, $failure);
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
     * @param bool $concurrent Fork a child process per due task (see tick()). Falls back to
     * sequential execution when ext-pcntl is not available.
     * @param int|null $maxProcesses The most task processes to have running at once (see
     * tick()), null for no limit.
     */
    public function run(float $sleepSeconds = 1.0, bool $concurrent = true, ?int $maxProcesses = null): void
    {
        $concurrent = $concurrent && self::supportsForking();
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
     * Collects the outcome of every finished child process, dispatching its post-run or
     * failure event. Safe to call from a SIGCHLD handler; does nothing without ext-pcntl.
     *
     * Outside of run(), a failure that no listener ignored is thrown once the whole batch is
     * reaped, so one broken task neither kills its siblings nor goes silently unnoticed.
     * Inside of run() nothing is thrown for it; it is logged as an error instead, the way an
     * ignored failure is everywhere. A listener may still throw, though, and called from a
     * signal handler that lands wherever the main loop happens to be, so the handler should
     * catch it and let the loop finish instead of unwinding it from there.
     */
    public function reapChildren(): void
    {
        if ([] === $this->children || $this->terminating || !self::supportsForking()) {
            return;
        }

        $failure = null;

        // Only the processes we started: pcntl_wait() would also consume the exit status of a
        // child the host application forked, leaving its owner unable to collect it.
        foreach (array_keys($this->children) as $pid) {
            // A SIGCHLD handler may have re-entered this method and taken the entry already.
            if (!array_key_exists($pid, $this->children)) {
                continue;
            }

            if ($pid !== pcntl_waitpid($pid, $status, WNOHANG)) {
                continue;
            }

            [$task, $context] = $this->children[$pid];
            unset($this->children[$pid]);

            try {
                $this->handleChildOutcome($task, $context, $status, $pid);
            } catch (Throwable $error) {
                $failure = $this->firstFailure($failure, $error);
            }
        }

        if (null !== $failure) {
            throw $failure;
        }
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
     * The code a child exited with, or null where it did not exit at all. A wait status that
     * says nothing of either is answered with null rather than guessed at.
     */
    private static function exitCodeOf(int $status): ?int
    {
        $code = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : false;

        return false === $code ? null : $code;
    }

    /** The signal a child was terminated by, or null where it was not. */
    private static function signalOf(int $status): ?int
    {
        $signal = pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : false;

        return false === $signal ? null : $signal;
    }

    private static function supportsForking(): bool
    {
        return extension_loaded('pcntl') && function_exists('pcntl_fork');
    }

    /**
     * How long the loop may idle before the next tick: the time to the soonest pending run,
     * or the configured fallback when no schedule reports one.
     */
    private function computeSleep(float $fallback): float
    {
        $next = $this->nextAttemptDate();

        if (null === $next) {
            return $fallback;
        }

        return max(
            0.0,
            (float) $next->format('U.u') - (float) $this->clock->now()->format('U.u'),
        );
    }

    /**
     * The soonest moment a schedule has something for the loop to do: its next pending run, or
     * the end of the wait it is under after leaving a run due, whichever is later.
     *
     * Asked of each schedule on its own, so one waiting for room does not keep the loop from
     * waking for the others.
     */
    private function nextAttemptDate(): ?DateTimeImmutable
    {
        $next = null;

        foreach ($this->generators as $name => $generator) {
            $date = $generator->getNextRunDate();

            if (null === $date) {
                continue;
            }

            $retry = $this->retries[$name][0] ?? null;

            if (null !== $retry && $retry > $date) {
                $date = $retry;
            }

            if (null === $next || $date < $next) {
                $next = $date;
            }
        }

        return $next;
    }

    /**
     * Whether the loop is leaving this schedule alone for now, after it left a run due.
     *
     * Only the loop waits. A tick called for is the caller asking now, and is answered now.
     */
    private function isBackingOff(string $scheduleName): bool
    {
        if (!$this->looping) {
            return false;
        }

        $retry = $this->retries[$scheduleName][0] ?? null;

        return null !== $retry && $retry > $this->clock->now();
    }

    /**
     * Notes that a schedule left a run due, so the loop waits before asking again: a second,
     * and twice as long each time it asks and is turned away again, up to the limit.
     */
    private function backOff(string $scheduleName): void
    {
        if (isset($this->deferred[$scheduleName])) {
            return;
        }

        $this->deferred[$scheduleName] = true;
        $wait = isset($this->retries[$scheduleName])
            ? min($this->retries[$scheduleName][1] * 2, self::ADMISSION_RETRY_LIMIT_SECONDS)
            : self::ADMISSION_RETRY_SECONDS;

        $this->retries[$scheduleName] = [$this->clock->now()->modify(sprintf('+%d seconds', $wait)), $wait];
    }

    /**
     * Ends the wait of a schedule that started a run, unless the same tick also left one due.
     */
    private function admitted(string $scheduleName): void
    {
        if (!isset($this->deferred[$scheduleName])) {
            unset($this->retries[$scheduleName]);
        }
    }

    /**
     * Sleeps until the deadline, waking up early when a signal (a stop request or a finished
     * child, when a SIGCHLD handler is registered) interrupts the sleep.
     */
    private function sleep(float $seconds): void
    {
        $deadline = hrtime(true) + (int) ($seconds * 1_000_000_000);
        $this->roomFreed = false;

        // A child collected for a schedule that was waiting for room ends the sleep as well:
        // the room it was waiting for may be the room that child just gave back.
        while (!$this->shouldStop && !$this->roomFreed) {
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

    /**
     * Whether this run may be started here and now, and under which authority.
     *
     * Four answers, and only the first of them starts anything:
     *
     * - there is room and the task is not already running: the run is this planner's, claimed
     *   in the ledger where there is one;
     * - the task is already running and says its runs do not overlap: the run is recorded as
     *   skipped, which is a decision about that occurrence and moves the schedule past it;
     * - the ledger says the occurrence is another planner's, or is finished: the schedule moves
     *   past it with what the ledger says became of it, and nothing is run;
     * - the source has no room, or nothing can be said for certain of the task or of the
     *   record: the run is given back, so nothing is acknowledged and it is due again.
     *
     * The occurrence is claimed in the ledger before anything is decided for it in writing, a
     * skip and a run made in this process included: a claim is taken once, so of two planners
     * holding the same occurrence one records its decision and the other is told it is not its
     * to make. A run made in this process then says at once that it launched nothing, which is
     * what keeps it from counting as a worker: it holds no process and takes no capacity, being
     * the tick, and the tick is one run at a time.
     *
     * @param ExecutionAuthority|null $authority Set to the authority the run is held under,
     * which is null for a schedule with no ledger.
     */
    private function admit(
        RecurringTask $task,
        TaskContext $context,
        ?ExecutionAuthority &$authority,
        bool $async,
    ): bool {
        $authority = null;
        $name = $context->scheduleName;
        $schedule = $this->generators[$name]->getSchedule();
        $admission = $this->admissionOf($name);
        $ownership = new ExecutionOwnership($schedule);
        $skip = false;

        try {
            // Before the room: a task that does not overlap itself has decided this occurrence
            // whether or not there is room for it, and giving it back instead would leave it
            // due for the next tick to decide all over again.
            if (Overlap::Skip === $schedule->overlapOf($task)) {
                $skip = $this->hasRunningChild($context)
                    || $admission->isTaskRunning($context->taskId, $context->triggeredAt);

                if (!$skip && !$admission->isConclusive()) {
                    // More is under way than was read, and the task may be among the rest. A
                    // skip is written down for good, so it is not written on a guess.
                    $this->logger->warning(
                        'Schedule {schedule} has more under way than could be read, so task {task}'
                        . ' is left due until it can be told whether it is running.',
                        ['schedule' => $name, 'task' => $context->taskId],
                    );
                    $this->defer($context);

                    return false;
                }
            }

            if (!$skip && $async && !$admission->hasRoom($this->runningOf($name))) {
                $this->logger->info(
                    'Schedule {schedule} has no room for task {task}, which is left due.',
                    ['schedule' => $name, 'task' => $context->taskId],
                );
                $this->defer($context);

                return false;
            }

            $claim = $ownership->claim($context, $this->clock->now());

            if (null !== $claim && !$claim->isAccepted()) {
                $this->refused($context, $claim);

                return false;
            }

            $authority = $claim?->record?->authority;

            if ($skip) {
                $this->logger->warning(
                    'Task {id} of schedule {schedule} is still running, skipping this run.',
                    ['id' => $context->taskId, 'schedule' => $name],
                );
                $this->settle($context, $authority, TaskStatus::Skipped);
                $authority = null;

                return false;
            }

            if (null !== $authority) {
                if ($async) {
                    $admission->claimed(ExecutionOwnership::identityOf($context));
                } elseif (!$this->provenNotStarted($context, $authority)) {
                    $authority = null;

                    return false;
                }
            }
        } catch (Throwable $error) {
            // The occurrence was claimed in the checkpoint as the generator was drained, and
            // nothing has been decided about it here, so it goes back rather than waiting for
            // its window to run out.
            $this->release($context);

            throw $error;
        }

        $this->admitted($name);

        return true;
    }

    /**
     * Answers a claim the ledger refused.
     */
    private function refused(TaskContext $context, TransitionResult $claim): void
    {
        $outcome = $claim->record?->outcome;

        if (TransitionStatus::AlreadyTerminal === $claim->status && null !== $outcome) {
            // Finished, and the ledger says how: by another planner, or by this one in a tick
            // that could not write the checkpoint afterwards. The work is not done again.
            $this->logger->info(
                'Task {task} of schedule {schedule} is already recorded as {outcome}, so it is not run again.',
                ['task' => $context->taskId, 'schedule' => $context->scheduleName, 'outcome' => $outcome->value],
            );
            $this->resolve($context, ExecutionOwnership::statusOf($outcome));

            return;
        }

        if (
            TransitionStatus::PhaseNotAllowed === $claim->status
            && ExecutionPhase::Admitted === $claim->record?->phase
            && $claim->record->holdsProcess()
        ) {
            // Given to another attempt, and the process of the one before is still held. A
            // worker started now would be one the record has no room to write down, so the run
            // waits for that process to be given up.
            $this->logger->warning(
                'Task {task} of schedule {schedule} still holds the process of an earlier attempt,'
                . ' so it is left due until that process is given up.',
                ['task' => $context->taskId, 'schedule' => $context->scheduleName],
            );
            $this->defer($context);

            return;
        }

        if (
            TransitionStatus::AlreadyTerminal === $claim->status
            || TransitionStatus::PhaseNotAllowed === $claim->status
        ) {
            // Another planner holds this occurrence. The ledger accounts for it from here, so
            // the schedule moves past it.
            $this->logger->info(
                'Task {task} of schedule {schedule} is held elsewhere, so it is not started here.',
                ['task' => $context->taskId, 'schedule' => $context->scheduleName],
            );
            $this->resolve($context, TaskStatus::Skipped);

            return;
        }

        // The record is not where a claim can be made from, and nothing says who has it. It
        // goes back rather than being written off.
        $this->logger->warning(
            'Task {task} of schedule {schedule} could not be claimed ({status}), so it is left due.',
            ['task' => $context->taskId, 'schedule' => $context->scheduleName, 'status' => $claim->status->value],
        );
        $this->release($context);
    }

    /**
     * Gives a run back because it cannot be decided now, and has the loop wait before it asks
     * again.
     */
    private function defer(TaskContext $context): void
    {
        $this->backOff($context->scheduleName);
        $this->release($context);
    }

    /**
     * What this schedule may start, for the tick at hand.
     */
    private function admissionOf(string $scheduleName): Admission
    {
        if (isset($this->admissions[$scheduleName])) {
            return $this->admissions[$scheduleName];
        }

        $running = [];

        foreach ($this->children as [, $context]) {
            if ($context->scheduleName === $scheduleName) {
                $running[] = ExecutionOwnership::identityOf($context);
            }
        }

        return $this->admissions[$scheduleName] = new Admission(
            $this->generators[$scheduleName]->getSchedule(),
            $running,
            array_keys($this->released[$scheduleName] ?? []),
        );
    }

    /**
     * Forgets the executions given back that the ledger no longer shows as under way.
     */
    private function forgetCaughtUp(): void
    {
        foreach ($this->admissions as $name => $admission) {
            foreach ($admission->caughtUp() as $key) {
                unset($this->released[$name][$key]);
            }
        }
    }

    /**
     * Notes that the ledger took the process of a run back, so that a read still showing it
     * held is not what the runs behind it are decided on.
     */
    private function gaveBack(TaskContext $context): void
    {
        $name = $context->scheduleName;
        $identity = ExecutionOwnership::identityOf($context);

        ($this->admissions[$name] ?? null)?->released($identity);

        if (null === $this->generators[$name]->getSchedule()->getLedgerQueries()) {
            return;
        }

        $this->released[$name][$identity->key()] = true;

        if (count($this->released[$name]) > self::RELEASED_KEPT) {
            unset($this->released[$name][array_key_first($this->released[$name])]);
        }
    }

    /**
     * How many runs of one schedule this process has going.
     */
    private function runningOf(string $scheduleName): int
    {
        $running = 0;

        foreach ($this->children as [, $context]) {
            if ($context->scheduleName === $scheduleName) {
                ++$running;
            }
        }

        return $running;
    }

    /**
     * Stops counting a run this tick claimed and then did not start, so the room it took is
     * there for the runs behind it rather than for the tick after this one.
     */
    private function gaveUp(TaskContext $context): void
    {
        $admission = $this->admissions[$context->scheduleName] ?? null;
        $admission?->gaveUp(ExecutionOwnership::identityOf($context));
    }

    /**
     * Records what became of a run that held no process of its own, in the ledger and then with
     * the schedule: one skipped, one made in the tick itself, one whose launch came to nothing.
     *
     * The schedule moves past the occurrence only once the ledger has an outcome for it. Where
     * the ledger refuses the write, the record has been given to another attempt since, and an
     * acknowledgement here would be of work the ledger still holds open: the run stays claimed
     * in the checkpoint, and is answered from the ledger when it is next offered.
     */
    private function settle(TaskContext $context, ?ExecutionAuthority $authority, TaskStatus $status): void
    {
        if (null !== $authority) {
            $schedule = $this->generators[$context->scheduleName]->getSchedule();
            $written = (new ExecutionOwnership($schedule))->resolved($context, $authority, $status, $this->clock->now());

            if (!ExecutionOwnership::settles($written)) {
                $this->logger->warning(
                    'The ledger refused what became of task {task} of schedule {schedule} ({status}),'
                    . ' so the schedule does not move past it.',
                    [
                        'task' => $context->taskId,
                        'schedule' => $context->scheduleName,
                        'status' => $written?->status->value,
                    ],
                );

                return;
            }
        }

        $this->resolve($context, $status);
    }

    /**
     * Ends a run this planner claimed for a worker and then started none for: the record says
     * nothing was launched and what became of the run, and the room the claim took comes back
     * with it, in this tick and in the ledger.
     */
    private function abandon(TaskContext $context, ?ExecutionAuthority $authority, TaskStatus $status): void
    {
        $this->provenNotStarted($context, $authority);
        $this->gaveUp($context);
        $this->settle($context, $authority, $status);
    }

    /**
     * Records that nothing was started for a run this planner had claimed, and says whether the
     * ledger took that down.
     *
     * True is what lets the run be made in this process instead. A ledger that refused has
     * given the execution to another attempt since the claim, and work begun here would be
     * work the record does not know of: the run stays claimed in the checkpoint, and is
     * answered from the ledger when it is next offered. A ledger that could not be written to
     * throws, which the caller treats the same way.
     */
    private function provenNotStarted(TaskContext $context, ?ExecutionAuthority $authority): bool
    {
        if (null === $authority) {
            return true;
        }

        $schedule = $this->generators[$context->scheduleName]->getSchedule();
        $written = (new ExecutionOwnership($schedule))->notLaunched($context, $authority, $this->clock->now());

        if (null === $written || $written->isAccepted()) {
            return true;
        }

        $this->logger->warning(
            'The ledger refused that nothing was started for task {task} of schedule {schedule}'
            . ' ({status}), so the task is not run here.',
            [
                'task' => $context->taskId,
                'schedule' => $context->scheduleName,
                'status' => $written->status->value,
            ],
        );

        return false;
    }

    /**
     * Records what the run of a child came to in the ledger and gives the process it held
     * back, and says whether the schedule may move past the occurrence.
     *
     * Two writes with two answers. The outcome is what the schedule waits on, as it does in
     * {@see self::settle()}: refused, the record has been given to another attempt, and the
     * run stays claimed in the checkpoint. The release is what returns the room, and names the
     * launch the ledger accepted for this child; a child with none has nothing to give back.
     */
    private function finish(
        TaskContext $context,
        ?ExecutionAuthority $authority,
        ?LaunchDescription $launch,
        TaskStatus $status,
        ?ProcessObservation $observation,
    ): bool {
        if (null === $authority) {
            return true;
        }

        $ownership = new ExecutionOwnership($this->generators[$context->scheduleName]->getSchedule());
        $written = $ownership->resolved($context, $authority, $status, $this->clock->now());

        if (null !== $launch) {
            $release = $ownership->released($context, $authority, $launch, $observation, $this->clock->now());

            if (null !== $release && $release->isAccepted()) {
                $this->gaveBack($context);
            }
        }

        if (ExecutionOwnership::settles($written)) {
            return true;
        }

        $this->logger->warning(
            'The ledger refused what became of task {task} of schedule {schedule} ({status}),'
            . ' so the schedule does not move past it.',
            [
                'task' => $context->taskId,
                'schedule' => $context->scheduleName,
                'status' => $written?->status->value,
            ],
        );

        return false;
    }

    /**
     * The launch the ledger accepted for a child, taken out of what is kept for it.
     */
    private function launchOf(int $pid): ?LaunchDescription
    {
        $launch = $this->launches[$pid] ?? null;
        unset($this->launches[$pid]);

        return $launch;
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

    /** Hands the claim of a forked run over to the child process that is executing it. */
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
     * Starts the task in a child process. The pre-run event and the before listeners run in
     * the parent, so cancellation never pays for a fork; the post-run and failure events are
     * dispatched back in the parent when the child is reaped.
     */
    private function forkTask(
        RecurringTask $task,
        TaskContext $context,
        ?ExecutionAuthority $authority,
        ?Throwable &$failure,
    ): void {
        try {
            $proceed = $this->beforeRun($task, $context);
        } catch (Throwable $error) {
            // A listener failed with the run already claimed. No child was started, and a claim
            // left standing would hold a slot for a worker that does not exist.
            $failure = $this->firstFailure($failure, $error);

            try {
                $this->abandon($context, $authority, TaskStatus::Failed);
            } catch (Throwable $error) {
                $failure = $this->firstFailure($failure, $error);
            }

            return;
        }

        if (!$proceed) {
            $this->abandon($context, $authority, TaskStatus::Cancelled);

            return;
        }

        // SIGCHLD must not arrive between the fork and the line recording the pid: the
        // handler would reap a child it does not know about yet and drop its outcome, and
        // the entry written afterwards would then be waited on forever.
        $blocked = self::blockChildSignal();

        $pid = pcntl_fork();

        if (0 === $pid) {
            $this->runChild($task, $context);
        }

        if (-1 === $pid) {
            self::unblockChildSignal($blocked);

            // Forking is refused (e.g. resource limits): run inline rather than drop the run.
            // Said before the run rather than after it: no child exists, and the record would
            // otherwise hold a slot for one for as long as the task takes here. And only once
            // the ledger has taken it down: one that refused, or could not be written to, has
            // not agreed that this run is still this planner's to make.
            try {
                $proven = $this->provenNotStarted($context, $authority);
            } catch (Throwable $error) {
                $proven = false;
                $failure = $this->firstFailure($failure, $error);
            }

            $this->gaveUp($context);

            if (!$proven) {
                return;
            }

            try {
                $status = $this->executeTask($task, $context);
            } catch (Throwable $error) {
                $status = TaskStatus::Failed;
                $failure = $this->firstFailure($failure, $error);
            }

            try {
                $this->settle($context, $authority, $status);
            } catch (Throwable $error) {
                $failure = $this->firstFailure($failure, $error);
            }

            return;
        }

        $this->children[$pid] = [$task, $context];

        if (null !== $authority) {
            $this->authorities[$pid] = $authority;

            try {
                $launched = (new ExecutionOwnership($this->generators[$context->scheduleName]->getSchedule()))
                    ->launched($context, $authority, $pid, $this->clock->now());
                $launch = true === $launched?->isAccepted() ? $launched->record?->process : null;

                if (null !== $launch) {
                    // Kept with the child: it is the process this run gives back when the
                    // child is collected, as the ledger wrote it down.
                    $this->launches[$pid] = $launch;
                } elseif (null !== $launched) {
                    $this->logger->warning(
                        'The ledger refused the launch of task {task} of schedule {schedule}'
                        . ' ({status}); its process {pid} is running and is not in the record.',
                        [
                            'task' => $context->taskId,
                            'schedule' => $context->scheduleName,
                            'status' => $launched->status->value,
                            'pid' => $pid,
                        ],
                    );
                }
            } catch (Throwable $error) {
                $failure = $this->firstFailure($failure, $error);
            }
        }

        try {
            $this->assignChildOwner($context, $pid);
        } catch (Throwable $error) {
            $failure = $this->firstFailure($failure, $error);
        }

        self::unblockChildSignal($blocked);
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
     * The child's whole lifespan: run the task and report through the exit code. The full
     * error cannot cross to the parent, so it is logged here, next to where it happened.
     *
     * Note the child shares the parent's open sockets and connections; handlers meant for the
     * daemon should acquire their own instead of reusing ones opened before the fork.
     */
    private function runChild(RecurringTask $task, TaskContext $context): never
    {
        // The fork copied the parent's bookkeeping along with its signal handlers. Left as
        // they are, the inherited SIGCHLD handler would reap the subprocesses the task itself
        // starts, and the inherited SIGTERM handler would swallow the stop request a shutdown
        // sends, leaving SIGKILL as the only way to end this process.
        $this->children = [];
        $this->authorities = [];
        $this->launches = [];
        $this->terminating = false;
        self::restoreDefaultSignalHandlers();

        // Whatever the parent had buffered before the fork belongs to the parent, which
        // writes it out itself; releasing the buffers here also keeps the task's own output
        // from piling up in a buffer nothing will ever flush.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        // Only once the parent's buffers are gone, so that a warning about the renaming
        // reaches the error log instead of a buffer nothing will flush.
        self::nameChildProcess($context);

        try {
            $this->handler->handle($task->getTask(), $context);
        } catch (Throwable $error) {
            $this->logger->error(
                'Task {id} of schedule {schedule} failed: {error}',
                ['id' => $context->taskId, 'schedule' => $context->scheduleName, 'error' => $error->getMessage()],
            );

            self::exitChild(1);
        }

        self::exitChild(0);
    }

    /**
     * Names the process after the task it runs, so that `ps` and `/proc` tell the task
     * processes apart instead of showing a copy of the daemon's own command line for each
     * of them, and so that one left behind by a daemon that died can still be recognized.
     *
     * Does nothing on macOS, where the call warns instead of renaming anything.
     */
    private static function nameChildProcess(TaskContext $context): void
    {
        // Registered by the CLI SAPI alone, and a common entry of disable_functions; the
        // daemon itself runs anywhere pcntl does.
        if ('Darwin' === PHP_OS_FAMILY || !function_exists('cli_set_process_title')) {
            return;
        }

        cli_set_process_title(sprintf('task %s of schedule %s', $context->taskId, $context->scheduleName));
    }

    /**
     * Ends the child without PHP's shutdown sequence, which would otherwise run over
     * everything the fork copied: the destructor of a connection the parent is still using
     * would say goodbye on its behalf, and shutdown functions registered before the fork
     * would run a second time. Handing the process image to a shell that does nothing but
     * exit skips all of it and still reports the outcome through the exit status.
     *
     * Falls back to a plain exit where that is not possible; the stream writes made up to
     * here are not buffered by PHP, so neither path loses them.
     */
    private static function exitChild(int $code): never
    {
        flush();

        if (function_exists('pcntl_exec') && is_executable(self::EXIT_SHELL)) {
            pcntl_exec(self::EXIT_SHELL, ['-c', 'exit ' . $code]);
        }

        exit($code);
    }

    /**
     * Turns a child's exit status into the same events an inline run would have produced.
     */
    private function handleChildOutcome(RecurringTask $task, TaskContext $context, int $status, int $pid): void
    {
        $schedule = $this->generators[$context->scheduleName]->getSchedule();
        $failure = null;
        $authority = $this->authorities[$pid] ?? null;
        unset($this->authorities[$pid]);
        $launch = $this->launchOf($pid);

        // A child of this schedule is gone, and with it may be the reason the schedule was
        // left waiting for room: the loop asks again rather than sitting the wait out.
        if (isset($this->retries[$context->scheduleName])) {
            unset($this->retries[$context->scheduleName]);
            $this->roomFreed = true;
        }

        // What was seen of the process, which is how a backlog read later says on what evidence
        // the capacity it held was given back.
        $observation = new ProcessObservation(
            exitCode: self::exitCodeOf($status),
            signal: self::signalOf($status),
        );

        if (pcntl_wifexited($status) && 0 === pcntl_wexitstatus($status)) {
            try {
                if ($this->finish($context, $authority, $launch, TaskStatus::Done, $observation)) {
                    $this->resolve($context, TaskStatus::Done, $pid);
                }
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
            if ($this->finish($context, $authority, $launch, TaskStatus::Failed, $observation)) {
                $this->resolve($context, TaskStatus::Failed, $pid);
            }
        } catch (Throwable $error) {
            $failure = $error;
        }

        $error = new RuntimeException(
            pcntl_wifexited($status)
                ? sprintf('The task process exited with code %d.', pcntl_wexitstatus($status))
                : sprintf('The task process was terminated by signal %d.', pcntl_wtermsig($status)),
        );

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

    /**
     * On the way out, asks the still-running children to stop and waits for them briefly, so
     * a reload or deploy does not strand task processes. Their outcomes are not turned into
     * events: a shutdown is not a task failure.
     */
    private function terminateChildren(): void
    {
        if ([] === $this->children || !self::supportsForking()) {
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
     * Records what became of a child collected during shutdown, and forgets it.
     *
     * A claim outlives the process that holds it, so a child left claimed here is handed out
     * again by the next scheduler and its task runs a second time — including one that had
     * finished its work and was only signalled on the way out. No event is dispatched: a
     * shutdown is not a task failure, which is what the caller's documentation says. A status
     * that could not be collected leaves the run claimed, because nothing was learned about it.
     *
     * A failure to record is handed back rather than thrown: every other child still has to be
     * stopped and collected, and one that cannot be written about would otherwise leave the
     * ones behind it running with nobody to reap them. The run it belongs to stays claimed
     * until its reclaim window runs out, which is what an unrecorded outcome always means.
     *
     * @param Throwable|null $failure The failure of an earlier child, if any.
     *
     * @return Throwable|null The one to report once the shutdown is through.
     */
    private function resolveStoppedChild(int $pid, TaskContext $context, ?int $status, ?Throwable $failure): ?Throwable
    {
        if (null === $status) {
            return $failure;
        }

        $taskStatus = pcntl_wifexited($status) && 0 === pcntl_wexitstatus($status)
            ? TaskStatus::Done
            : TaskStatus::Failed;

        try {
            // The process this run held is gone, and a shutdown is not a reason to leave the
            // ledger holding it: the capacity it took comes back here as it would on any other
            // collection of a child.
            $authority = $this->authorities[$pid] ?? null;
            unset($this->authorities[$pid]);

            $settled = $this->finish(
                $context,
                $authority,
                $this->launchOf($pid),
                $taskStatus,
                new ProcessObservation(
                    exitCode: self::exitCodeOf($status),
                    signal: self::signalOf($status),
                ),
            );

            if ($settled) {
                $this->resolve($context, $taskStatus, $pid);
            }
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
        if (!function_exists('posix_kill')) {
            // Without ext-posix there is no way to ask them to stop, and waiting for tasks of
            // unknown length would hang the shutdown instead of ending it: let them finish on
            // their own and be reaped by init.
            $this->logger->warning(
                'Leaving {count} task process(es) behind: ext-posix is required to stop them.',
                ['count' => count($this->children)],
            );
            $this->children = [];

            return;
        }

        foreach (array_keys($this->children) as $pid) {
            posix_kill($pid, SIGTERM);
        }

        $deadline = hrtime(true) + self::TERMINATION_TIMEOUT_SECONDS * 1_000_000_000;
        $pending = array_keys($this->children);
        /** @var list<array{int, TaskContext, int|null}> $collected */
        $collected = [];

        while (true) {
            foreach ($pending as $index => $pid) {
                // Anything but "still running" ends the wait for this one, a vanished child
                // (-1) included - there is nothing left to collect from it.
                $reaped = pcntl_waitpid($pid, $status, WNOHANG);

                if (0 !== $reaped) {
                    $child = $this->children[$pid] ?? null;
                    unset($this->children[$pid], $pending[$index]);

                    if (null !== $child) {
                        $collected[] = [$pid, $child[1], $pid === $reaped ? $status : null];
                    }
                }
            }

            if ([] === $pending) {
                break;
            }

            if (hrtime(true) >= $deadline) {
                foreach ($pending as $pid) {
                    posix_kill($pid, SIGKILL);
                    // Just killed, so this returns at once; a signal interrupting it (-1)
                    // still ends the wait rather than looping on a process that is gone.
                    $reaped = pcntl_waitpid($pid, $status);
                    $child = $this->children[$pid] ?? null;
                    unset($this->children[$pid]);

                    if (null !== $child) {
                        $collected[] = [$pid, $child[1], $pid === $reaped ? $status : null];
                    }
                }

                break;
            }

            usleep(10_000);
        }

        // Every child is stopped and collected before any outcome is written, so a slow or
        // contested schedule lock cannot eat into the SIGTERM grace window or delay SIGKILL.
        $failure = null;

        foreach ($collected as [$pid, $context, $status]) {
            $failure = $this->resolveStoppedChild($pid, $context, $status, $failure);
        }

        if (null !== $failure) {
            throw $failure;
        }
    }

    /**
     * Keeps SIGCHLD from being delivered until the fork is recorded.
     *
     * @return bool Whether it has to be unblocked again, i.e. it was not blocked already.
     */
    private static function blockChildSignal(): bool
    {
        if (!function_exists('pcntl_sigprocmask')) {
            return false;
        }

        $previous = [];

        if (!pcntl_sigprocmask(SIG_BLOCK, [SIGCHLD], $previous)) {
            return false;
        }

        return !in_array(SIGCHLD, $previous, true);
    }

    private static function unblockChildSignal(bool $blocked): void
    {
        if ($blocked) {
            pcntl_sigprocmask(SIG_UNBLOCK, [SIGCHLD]);
        }
    }

    /**
     * Hands a freshly forked child the signal dispositions of a plain process, so the
     * handlers the daemon installed for itself do not act on its behalf.
     */
    private static function restoreDefaultSignalHandlers(): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }

        foreach ([SIGCHLD, SIGTERM, SIGINT] as $signal) {
            pcntl_signal($signal, SIG_DFL);
        }

        if (function_exists('pcntl_sigprocmask')) {
            pcntl_sigprocmask(SIG_UNBLOCK, [SIGCHLD]);
        }
    }
}
