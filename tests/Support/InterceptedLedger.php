<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Support;

use DateTimeImmutable;
use Throwable;
use Yiisoft\Scheduler\Ledger\ExecutionAuthority;
use Yiisoft\Scheduler\Ledger\ExecutionIdentity;
use Yiisoft\Scheduler\Ledger\ExecutionOutcome;
use Yiisoft\Scheduler\Ledger\ExecutionRecord;
use Yiisoft\Scheduler\Ledger\InMemoryLedger;
use Yiisoft\Scheduler\Ledger\LaunchDescription;
use Yiisoft\Scheduler\Ledger\LaunchFact;
use Yiisoft\Scheduler\Ledger\LedgerCommandInterface;
use Yiisoft\Scheduler\Ledger\LedgerQueryInterface;
use Yiisoft\Scheduler\Ledger\ProcessObservation;
use Yiisoft\Scheduler\Ledger\TransitionResult;

/**
 * An {@see InMemoryLedger} that keeps what it answered to each launch and which process each
 * release named, and that can be made to fail a launch the way a store that went down does.
 */
final class InterceptedLedger implements LedgerCommandInterface, LedgerQueryInterface
{
    /** Thrown from {@see self::recordLaunch()} instead of recording anything, while set. */
    public ?Throwable $launchFailure = null;

    /** @var list<TransitionResult> What was answered to each launch, in order. */
    public array $launches = [];

    /** @var list<LaunchDescription> The process each release named, in order. */
    public array $releases = [];

    private readonly InMemoryLedger $ledger;

    public function __construct()
    {
        $this->ledger = new InMemoryLedger();
    }

    public function admit(
        ExecutionIdentity $identity,
        string $sourceRevision,
        DateTimeImmutable $at,
        DateTimeImmutable $recoveryDeadline,
    ): ExecutionRecord {
        return $this->ledger->admit($identity, $sourceRevision, $at, $recoveryDeadline);
    }

    public function claim(ExecutionIdentity $identity, ExecutionAuthority $authority, DateTimeImmutable $at): TransitionResult
    {
        return $this->ledger->claim($identity, $authority, $at);
    }

    public function recordLaunch(
        ExecutionIdentity $identity,
        ExecutionAuthority $authority,
        LaunchFact $launch,
        ?LaunchDescription $process,
        DateTimeImmutable $at,
    ): TransitionResult {
        if (null !== $this->launchFailure) {
            throw $this->launchFailure;
        }

        return $this->launches[] = $this->ledger->recordLaunch($identity, $authority, $launch, $process, $at);
    }

    public function recordOutcome(
        ExecutionIdentity $identity,
        ExecutionAuthority $authority,
        ExecutionOutcome $outcome,
        DateTimeImmutable $at,
    ): TransitionResult {
        return $this->ledger->recordOutcome($identity, $authority, $outcome, $at);
    }

    public function releaseProcess(
        ExecutionIdentity $identity,
        ExecutionAuthority $authority,
        LaunchDescription $process,
        ?ProcessObservation $observation,
        DateTimeImmutable $at,
    ): TransitionResult {
        $this->releases[] = $process;

        return $this->ledger->releaseProcess($identity, $authority, $process, $observation, $at);
    }

    public function reauthorize(ExecutionIdentity $identity, ExecutionAuthority $expected, DateTimeImmutable $at): TransitionResult
    {
        return $this->ledger->reauthorize($identity, $expected, $at);
    }

    public function find(ExecutionIdentity $identity): ?ExecutionRecord
    {
        return $this->ledger->find($identity);
    }

    public function unresolved(string $source, int $limit, ?ExecutionIdentity $after = null): array
    {
        return $this->ledger->unresolved($source, $limit, $after);
    }

    public function holdingProcess(string $source, int $limit, ?ExecutionIdentity $after = null): array
    {
        return $this->ledger->holdingProcess($source, $limit, $after);
    }

    public function occupying(string $source, int $limit, ?ExecutionIdentity $after = null): array
    {
        return $this->ledger->occupying($source, $limit, $after);
    }
}
