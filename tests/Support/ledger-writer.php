<?php

declare(strict_types=1);

/**
 * Admits executions and records their outcomes through a connection of its own, for
 * DbLedgerTest to run several of at once against one SQLite file. Exits non-zero on the first
 * write the ledger refuses with an error.
 *
 * @var list<string> $argv The autoloader, the database file, then a name for this writer.
 */

use Yiisoft\Db\Sqlite\Connection;
use Yiisoft\Db\Sqlite\Driver;
use Yiisoft\Scheduler\Ledger\DbLedger;
use Yiisoft\Scheduler\Ledger\ExecutionIdentity;
use Yiisoft\Scheduler\Ledger\ExecutionOutcome;

require $argv[1];

$ledger = new DbLedger(new Connection(new Driver('sqlite:' . $argv[2])));

for ($i = 0; $i < 20; ++$i) {
    $identity = new ExecutionIdentity('writers', $argv[3] . '-' . $i, new DateTimeImmutable('@' . (1000 + $i)));
    $record = $ledger->admit($identity, 'rev-1', new DateTimeImmutable(), new DateTimeImmutable('+1 hour'));

    if (!$ledger->recordOutcome($identity, $record->authority, ExecutionOutcome::Done, new DateTimeImmutable())->isAccepted()) {
        exit(2);
    }
}
