<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Worker;

use Closure;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;
use Yiisoft\Scheduler\Handler\TaskHandlerInterface;
use Yiisoft\Scheduler\Ledger\ExecutionOutcome;
use Yiisoft\Scheduler\Ledger\ExecutionPhase;
use Yiisoft\Scheduler\Ledger\ExecutionRecord;
use Yiisoft\Scheduler\Ledger\LaunchFact;
use Yiisoft\Scheduler\Ledger\LedgerCommandInterface;
use Yiisoft\Scheduler\Ledger\LedgerQueryInterface;
use Yiisoft\Scheduler\Schedule;
use Yiisoft\Scheduler\TaskContext;

use function cli_set_process_title;
use function function_exists;
use function getmypid;
use function sprintf;

use const PHP_OS_FAMILY;

/**
 * Runs one admitted execution in a fresh process, once the ledger agrees it should. The
 * schedule and the handler are factories, so nothing is built for a worker that is refused.
 */
final class Worker
{
    public const EXIT_DONE = 0;
    public const EXIT_FAILED = 1;
    public const EXIT_INVALID_ENVELOPE = 64;
    /** The ledger does not hold this attempt as launched in this process. */
    public const EXIT_REJECTED = 77;
    /**
     * The schedule loaded is not the revision the occurrence was admitted under, or has no
     * revision named with {@see Schedule::revision()}.
     */
    public const EXIT_CONFIGURATION_CHANGED = 78;

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly LedgerCommandInterface&LedgerQueryInterface $ledger,
        private readonly ClockInterface $clock,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * @param Closure(string): ?Schedule $schedule Builds the schedule of the given name.
     * @param Closure(): TaskHandlerInterface $handler Builds the handler the task runs with.
     *
     * @return int One of the `EXIT_*` codes, for the process to end with.
     */
    public function run(WorkerEnvelope $envelope, Closure $schedule, Closure $handler): int
    {
        $identity = $envelope->identity;
        $log = [
            'task' => $identity->taskId,
            'schedule' => $identity->source,
            'attempt' => $envelope->attempt,
        ];

        $record = $this->ledger->find($identity);
        $refusal = null === $record
            ? 'the ledger has no record of the execution'
            : $this->refusal($record, $envelope);

        if (null !== $refusal) {
            $this->logger->warning(
                'Worker for task {task} of schedule {schedule}, attempt {attempt}, refused: ' . $refusal . '.',
                $log,
            );

            return self::EXIT_REJECTED;
        }

        $loaded = $schedule($identity->source);
        $task = $loaded?->getTask($identity->taskId);

        if (null === $loaded || null === $task || $loaded->getRevision() !== $envelope->sourceRevision) {
            $this->logger->warning(
                'Worker for task {task} of schedule {schedule}, attempt {attempt}, refused: the configuration'
                . ' loaded is not the revision the occurrence was admitted under.',
                $log,
            );

            return self::EXIT_CONFIGURATION_CHANGED;
        }

        // A revision worked out from the tasks stays what it was when the code behind a command
        // name or a closure changes, so it is no proof that this is the deployment the
        // occurrence was admitted under, whether or not the two read the same.
        if (!$loaded->hasNamedRevision()) {
            $this->logger->warning(
                'Worker for task {task} of schedule {schedule}, attempt {attempt}, refused: the schedule'
                . ' loaded has no revision named with Schedule::revision().',
                $log,
            );

            return self::EXIT_CONFIGURATION_CHANGED;
        }

        self::name($envelope);

        // In the timezone it was admitted in, which the envelope carries: a trigger asked
        // about a date in another one may answer with a different next run than the planner
        // was given, or with the same one in a timezone the task was not written for.
        $occurrence = $identity->occurrence;
        $next = $task->getTrigger()->getNextRunDate($occurrence);

        $context = new TaskContext(
            $identity->source,
            $identity->taskId,
            $task->getTrigger(),
            $occurrence,
            $next,
        );

        // Written before the work begins and decided by the ledger: the moment is what a limit
        // on the run is counted from, and a second process taking itself for this worker is
        // refused here rather than running the task a second time.
        $start = $this->ledger->recordStart($identity, $envelope->authority, $this->clock->now());

        if (!$start->isAccepted()) {
            $this->logger->warning(
                'Worker for task {task} of schedule {schedule}, attempt {attempt}, refused: the ledger did not'
                . ' record its start ({status}).',
                [...$log, 'status' => $start->status->name],
            );

            return self::EXIT_REJECTED;
        }

        try {
            $handler()->handle($task->getTask(), $context);
            $outcome = ExecutionOutcome::Done;
        } catch (Throwable $error) {
            $this->logger->error(
                'Task {task} of schedule {schedule} failed: {error}',
                [...$log, 'error' => $error->getMessage(), 'exception' => $error],
            );
            $outcome = ExecutionOutcome::Failed;
        }

        $result = $this->ledger->recordOutcome($identity, $envelope->authority, $outcome, $this->clock->now());

        if (!$result->isAccepted()) {
            $this->logger->warning(
                'The outcome of task {task} of schedule {schedule}, attempt {attempt}, was not recorded: {status}.',
                [...$log, 'status' => $result->status->name],
            );
        }

        return ExecutionOutcome::Done === $outcome ? self::EXIT_DONE : self::EXIT_FAILED;
    }

    /** Why the ledger does not let this process run the execution, or null when it does. */
    private function refusal(ExecutionRecord $record, WorkerEnvelope $envelope): ?string
    {
        if (!$record->authority->equals($envelope->authority) || $record->attempt !== $envelope->attempt) {
            return 'a later attempt holds the execution';
        }

        if ($record->sourceRevision !== $envelope->sourceRevision) {
            return 'the execution was admitted under another revision';
        }

        if ($record->isTerminal()) {
            return 'the execution already has an outcome';
        }

        if (ExecutionPhase::Launched !== $record->phase || LaunchFact::Started !== $record->launch || null === $record->process) {
            return 'the launch of this attempt is not recorded as started';
        }

        $pid = getmypid();

        if (false === $pid || $record->process->contradicts(ProcessDescriber::describe($pid))) {
            return 'the execution was launched in another process';
        }

        return null;
    }

    /** Names the process after its run, so `ps` tells workers apart. */
    private static function name(WorkerEnvelope $envelope): void
    {
        if ('Darwin' === PHP_OS_FAMILY || !function_exists('cli_set_process_title')) {
            return;
        }

        @cli_set_process_title(sprintf(
            'scheduler worker: task %s of schedule %s at %s, attempt %d',
            $envelope->identity->taskId,
            $envelope->identity->source,
            $envelope->identity->occurrence->format('Y-m-d\TH:i:sP'),
            $envelope->attempt,
        ));
    }
}
