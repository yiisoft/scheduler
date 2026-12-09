<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Support;

use DateTimeImmutable;
use Yiisoft\Scheduler\Exception\RuntimeException;
use Yiisoft\Scheduler\Ledger\ExecutionAuthority;
use Yiisoft\Scheduler\Ledger\ExecutionIdentity;
use Yiisoft\Scheduler\Ledger\ExecutionOutcome;
use Yiisoft\Scheduler\Ledger\ExecutionRecord;
use Yiisoft\Scheduler\Ledger\LaunchDescription;
use Yiisoft\Scheduler\Ledger\LaunchFact;
use Yiisoft\Scheduler\Ledger\LedgerCommandInterface;
use Yiisoft\Scheduler\Ledger\LedgerQueryInterface;
use Yiisoft\Scheduler\Ledger\ProcessObservation;
use Yiisoft\Scheduler\Ledger\TransitionResult;

/**
 * A ledger that cannot write, which is how a store that is down behaves.
 */
final class UnwritableLedger implements LedgerCommandInterface, LedgerQueryInterface
{
    public function admit(
        ExecutionIdentity $identity,
        string $sourceRevision,
        DateTimeImmutable $at,
        DateTimeImmutable $recoveryDeadline,
    ): ExecutionRecord {
        throw new RuntimeException('The ledger could not be written to.');
    }

    public function claim(
        ExecutionIdentity $identity,
        ExecutionAuthority $authority,
        DateTimeImmutable $at,
    ): TransitionResult {
        throw new RuntimeException('The ledger could not be written to.');
    }

    public function recordLaunch(
        ExecutionIdentity $identity,
        ExecutionAuthority $authority,
        LaunchFact $launch,
        ?LaunchDescription $process,
        DateTimeImmutable $at,
    ): TransitionResult {
        throw new RuntimeException('The ledger could not be written to.');
    }

    public function recordStart(
        ExecutionIdentity $identity,
        ExecutionAuthority $authority,
        DateTimeImmutable $at,
    ): TransitionResult {
        throw new RuntimeException('The ledger could not be written to.');
    }

    public function recordOutcome(
        ExecutionIdentity $identity,
        ExecutionAuthority $authority,
        ExecutionOutcome $outcome,
        DateTimeImmutable $at,
    ): TransitionResult {
        throw new RuntimeException('The ledger could not be written to.');
    }

    public function releaseProcess(
        ExecutionIdentity $identity,
        ExecutionAuthority $authority,
        LaunchDescription $process,
        ?ProcessObservation $observation,
        DateTimeImmutable $at,
    ): TransitionResult {
        throw new RuntimeException('The ledger could not be written to.');
    }

    public function reauthorize(
        ExecutionIdentity $identity,
        ExecutionAuthority $expected,
        DateTimeImmutable $at,
    ): TransitionResult {
        throw new RuntimeException('The ledger could not be written to.');
    }

    public function find(ExecutionIdentity $identity): ?ExecutionRecord
    {
        return null;
    }

    public function unresolved(string $source, int $limit, ?ExecutionIdentity $after = null): array
    {
        return [];
    }

    public function holdingProcess(string $source, int $limit, ?ExecutionIdentity $after = null): array
    {
        return [];
    }
}
