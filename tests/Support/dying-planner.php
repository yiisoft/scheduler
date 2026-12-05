<?php

declare(strict_types=1);

/**
 * A planner that starts a worker and is killed while the worker is still running, for
 * WorkerProcessTest. Ends by SIGKILL, so nothing of its shutdown runs.
 *
 * @var list<string> $argv The autoloader, then the test directory.
 */

use Yiisoft\Db\Sqlite\Connection;
use Yiisoft\Db\Sqlite\Driver;
use Yiisoft\Scheduler\Handler\CallableTaskHandler;
use Yiisoft\Scheduler\Ledger\DbLedger;
use Yiisoft\Scheduler\Scheduler;
use Yiisoft\Scheduler\Tests\Support\InMemoryCache;
use Yiisoft\Scheduler\Tests\Support\TestClock;
use Yiisoft\Scheduler\Tests\Support\WorkerFixture;
use Yiisoft\Scheduler\Worker\WorkerLauncher;

require $argv[1];

$dir = $argv[2];

$ledger = new DbLedger(new Connection(new Driver('sqlite:' . $dir . '/ledger.sqlite')));
$ledger->createTable();

$clock = new TestClock();
$schedule = WorkerFixture::schedule('blocking', $dir)->ledger($ledger)->stateful(new InMemoryCache());
$scheduler = new Scheduler(
    [$schedule],
    new CallableTaskHandler(),
    $clock,
    null,
    null,
    new WorkerLauncher([\PHP_BINARY, __DIR__ . '/worker.php', $argv[1], 'blocking', $dir]),
);

$scheduler->tick();
$clock->advance('+1 minute');
$scheduler->tick(true);

$deadline = microtime(true) + 15;

while (!file_exists("$dir/runs") && microtime(true) < $deadline) {
    usleep(10_000);
}

// 9 rather than SIGKILL, which is defined by ext-pcntl and not ext-posix.
posix_kill((int) getmypid(), 9);
