<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Support;

use DateTimeImmutable;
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
 * An {@see InMemoryLedger} that also keeps every record as admission left it.
 *
 * The tests above are about what is written down before an occurrence is emitted, and what
 * happens to it afterwards is another ticket's: a run the scheduler makes and resolves is no
 * longer unresolved, which would make the ledger look empty to a test asking it that way.
 */
final class AdmittedLedger implements LedgerCommandInterface, LedgerQueryInterface
{
    /**
     * @var list<ExecutionRecord>
     */
    private array $admitted = [];

    private readonly InMemoryLedger $ledger;

    public function __construct()
    {
        $this->ledger = new InMemoryLedger();
    }

    /**
     * The records of this source as they were admitted, oldest occurrence first.
     *
     * @return list<ExecutionRecord>
     */
    public function admissions(string $source = 'default'): array
    {
        $admitted = [];

        foreach ($this->admitted as $record) {
            if ($record->identity->source === $source) {
                $admitted[] = $record;
            }
        }

        return $admitted;
    }

    public function admit(
        ExecutionIdentity $identity,
        string $sourceRevision,
        DateTimeImmutable $at,
        DateTimeImmutable $recoveryDeadline,
    ): ExecutionRecord {
        $known = $this->ledger->find($identity);
        $record = $this->ledger->admit($identity, $sourceRevision, $at, $recoveryDeadline);

        if (null === $known) {
            $this->admitted[] = $record;
        }

        return $record;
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
        return $this->ledger->recordLaunch($identity, $authority, $launch, $process, $at);
    }

    public function recordStart(ExecutionIdentity $identity, ExecutionAuthority $authority, DateTimeImmutable $at): TransitionResult
    {
        return $this->ledger->recordStart($identity, $authority, $at);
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
        return $this->ledger->releaseProcess($identity, $authority, $process, $observation, $at);
    }

    public function reauthorize(ExecutionIdentity $identity, ExecutionAuthority $authority, DateTimeImmutable $at): TransitionResult
    {
        return $this->ledger->reauthorize($identity, $authority, $at);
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
}
