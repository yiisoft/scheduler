<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Support;

use Yiisoft\Scheduler\Ledger\ExecutionIdentity;
use Yiisoft\Scheduler\Ledger\ExecutionRecord;
use Yiisoft\Scheduler\Ledger\LedgerQueryInterface;

/**
 * A read side that is behind the ledger it reads: single records are found as they are, and
 * what is under way is whatever it was when {@see self::fallBehind()} was last called.
 *
 * This is what a replica looks like to a planner between a write and its arrival there.
 */
final class StaleLedgerQueries implements LedgerQueryInterface
{
    /** @var list<ExecutionRecord> */
    private array $occupying = [];

    public function __construct(private readonly LedgerQueryInterface $ledger) {}

    /**
     * Takes what is under way now as the answer given from here on.
     */
    public function fallBehind(string $source = 'default'): void
    {
        $this->occupying = $this->ledger->occupying($source, 1_000);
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
        return null === $after ? $this->occupying : [];
    }
}
