<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Worker;

use Closure;
use DateTimeZone;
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
use function date_default_timezone_get;
use function function_exists;
use function getmypid;
use function sprintf;

use const PHP_OS_FAMILY;

/**
 * Runs one admitted execution in a fresh process, and only once the ledger agrees it should.
 *
 * Each check comes before anything it would be wrong to build: the envelope is read before the
 * application is, the ledger is asked before the schedule is loaded, and the schedule has to
 * read the same as the one the occurrence was admitted under before the task handler exists.
 * A worker that is refused at any of them ends without running a line of the task.
 *
 * The schedule and the handler are given as factories for that reason. The ledger is not: it
 * is the one service a worker needs before it knows whether it has anything to do.
 */
final class Worker
{
    /** The task ran and succeeded. */
    public const EXIT_DONE = 0;
    /** The task ran and failed. */
    public const EXIT_FAILED = 1;
    /** The envelope could not be read: nothing of the application was built. */
    public const EXIT_INVALID_ENVELOPE = 64;
    /** The ledger does not hold this attempt as launched in this process. */
    public const EXIT_REJECTED = 77;
    /** The configuration loaded is not the one the occurrence was admitted under. */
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

        if (null === $loaded || null === $task || $loaded->revision() !== $envelope->sourceRevision) {
            // Never run under the configuration loaded instead: the task of this id may well
            // be a different task now, and the occurrence stays for recovery to decide on.
            $this->logger->warning(
                'Worker for task {task} of schedule {schedule}, attempt {attempt}, refused: the configuration'
                . ' loaded is not the revision the occurrence was admitted under.',
                $log,
            );

            return self::EXIT_CONFIGURATION_CHANGED;
        }

        self::name($envelope);

        // The envelope carries the occurrence as a timestamp, which reads back in UTC. The
        // trigger's own dates are in the timezone the planner saw this one in, so the task gets
        // it in that one too, rather than the same instant written differently.
        $next = $task->getTrigger()->getNextRunDate($identity->occurrence);
        $occurrence = $identity->occurrence->setTimezone(
            $next?->getTimezone() ?? new DateTimeZone(date_default_timezone_get()),
        );

        $context = new TaskContext(
            $identity->source,
            $identity->taskId,
            $task->getTrigger(),
            $occurrence,
            $next,
        );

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

    /**
     * Why the ledger does not let this process run the execution, or null when it does.
     */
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

    /**
     * Names the process after what it runs, so that an operator can tell the workers apart.
     * A name is not proof of anything: the ledger is what says which process holds what.
     */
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
