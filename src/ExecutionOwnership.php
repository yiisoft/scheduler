<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler;

use DateTimeImmutable;
use Yiisoft\Scheduler\Ledger\ExecutionAuthority;
use Yiisoft\Scheduler\Ledger\ExecutionIdentity;
use Yiisoft\Scheduler\Ledger\ExecutionOutcome;
use Yiisoft\Scheduler\Ledger\LaunchDescription;
use Yiisoft\Scheduler\Ledger\LaunchFact;
use Yiisoft\Scheduler\Ledger\ProcessObservation;
use Yiisoft\Scheduler\Ledger\TransitionResult;
use Yiisoft\Scheduler\Ledger\TransitionStatus;

use function gethostname;

/**
 * The planner's side of an execution's record: taking the right to launch it, saying what was
 * launched, saying what it came to, and giving the process back once there is nothing left of
 * it.
 *
 * This is what makes the executions of a source visible to the admission of the next one, in
 * this planner and in any other reading the same ledger. A schedule without a ledger has
 * nothing to write to, and every method here does nothing for it.
 */
final class ExecutionOwnership
{
    public function __construct(private readonly Schedule $schedule) {}

    /**
     * Takes the right to launch the run.
     *
     * Null where there is no ledger to take it from; otherwise the ledger's own answer, which
     * the caller reads to tell a run another planner is making from one it may have another go
     * at. A claim refused because the authority was not the record's is tried once more under
     * the authority the refusal came back with: the record is read where executions are read,
     * which may be a replica that has not caught up with a reauthorized attempt.
     */
    public function claim(TaskContext $context, DateTimeImmutable $at): ?TransitionResult
    {
        $ledger = $this->schedule->getLedger();

        if (null === $ledger) {
            return null;
        }

        $identity = self::identityOf($context);
        $result = $ledger->claim($identity, $this->authorityOf($identity), $at);

        if (TransitionStatus::StaleAuthority === $result->status && null !== $result->record) {
            $result = $ledger->claim($identity, $result->record->authority, $at);
        }

        return $result;
    }

    /**
     * Records what became of a run: one skipped because the task is already running, one made
     * in the tick itself, or one a worker made that has now been collected.
     *
     * Written under the authority the run was claimed with, so a record that has been given to
     * another attempt since refuses it. The ledger's answer is handed back for that reason: the
     * caller moves the schedule past the occurrence only where {@see self::settles()} says the
     * ledger has it settled.
     *
     * Null where there is no ledger to write to.
     */
    public function resolved(
        TaskContext $context,
        ExecutionAuthority $authority,
        TaskStatus $status,
        DateTimeImmutable $at,
    ): ?TransitionResult {
        return $this->schedule->getLedger()?->recordOutcome(
            self::identityOf($context),
            $authority,
            self::outcomeOf($status),
            $at,
        );
    }

    /**
     * Whether the ledger has an outcome for the occurrence after this write: the one just
     * written, or the one that was there already and is authoritative.
     *
     * Anything else leaves the occurrence open in the ledger, and a schedule that moved past it
     * would have acknowledged work nothing accounts for.
     */
    public static function settles(?TransitionResult $result): bool
    {
        return null === $result
            || $result->isAccepted()
            || TransitionStatus::AlreadyTerminal === $result->status;
    }

    /**
     * Records that a process was started for the run, and which one it is.
     *
     * @return TransitionResult|null The ledger's answer, null where there is no ledger. One
     * that was accepted carries the process as the ledger wrote it down, with the attempt that
     * launched it, and that description is the one {@see self::released()} is given.
     */
    public function launched(
        TaskContext $context,
        ExecutionAuthority $authority,
        int $pid,
        DateTimeImmutable $at,
    ): ?TransitionResult {
        return $this->schedule->getLedger()?->recordLaunch(
            self::identityOf($context),
            $authority,
            LaunchFact::Started,
            new LaunchDescription(self::host(), $pid),
            $at,
        );
    }

    /**
     * Records that nothing was started for the run after all, so that the next pass does not
     * have to find out from a process that never existed.
     *
     * @return TransitionResult|null The ledger's answer, null where there is no ledger.
     */
    public function notLaunched(
        TaskContext $context,
        ExecutionAuthority $authority,
        DateTimeImmutable $at,
    ): ?TransitionResult {
        return $this->schedule->getLedger()?->recordLaunch(
            self::identityOf($context),
            $authority,
            LaunchFact::ProvenNotStarted,
            null,
            $at,
        );
    }

    /**
     * Gives the process of a run back, which is what returns the capacity it occupied. That is
     * why it waits for the process to be gone rather than for the planner to stop caring about
     * it, and why it follows {@see self::resolved()}: an outcome written after the process was
     * released would be an outcome nobody was holding.
     *
     * @param LaunchDescription $process The process as the ledger accepted it from
     * {@see self::launched()} for this run. Not one read from the record since: a host and a
     * pid that match do not make the process the record holds now the one this planner
     * started.
     *
     * @return TransitionResult|null The ledger's answer, null where there is no ledger.
     */
    public function released(
        TaskContext $context,
        ExecutionAuthority $authority,
        LaunchDescription $process,
        ?ProcessObservation $observation,
        DateTimeImmutable $at,
    ): ?TransitionResult {
        return $this->schedule->getLedger()?->releaseProcess(
            self::identityOf($context),
            $authority,
            $process,
            $observation,
            $at,
        );
    }

    /**
     * What an outcome the ledger already holds is called where the schedule records it.
     */
    public static function statusOf(ExecutionOutcome $outcome): TaskStatus
    {
        return match ($outcome) {
            ExecutionOutcome::Done => TaskStatus::Done,
            ExecutionOutcome::Skipped => TaskStatus::Skipped,
            ExecutionOutcome::Cancelled => TaskStatus::Cancelled,
            ExecutionOutcome::Failed => TaskStatus::Failed,
        };
    }

    public static function identityOf(TaskContext $context): ExecutionIdentity
    {
        return new ExecutionIdentity($context->scheduleName, $context->taskId, $context->triggeredAt);
    }

    /**
     * The authority the record carries now, which is the first attempt's unless recovery has
     * put the execution back for another one.
     */
    private function authorityOf(ExecutionIdentity $identity): ExecutionAuthority
    {
        $record = $this->schedule->getLedgerQueries()?->find($identity);

        return $record->authority ?? ExecutionAuthority::forAttempt($identity, 1);
    }

    private static function outcomeOf(TaskStatus $status): ExecutionOutcome
    {
        return match ($status) {
            TaskStatus::Done => ExecutionOutcome::Done,
            TaskStatus::Skipped => ExecutionOutcome::Skipped,
            TaskStatus::Cancelled => ExecutionOutcome::Cancelled,
            default => ExecutionOutcome::Failed,
        };
    }

    private static function host(): string
    {
        $host = gethostname();

        return false === $host ? 'unknown' : $host;
    }
}
