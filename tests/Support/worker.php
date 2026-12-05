<?php

declare(strict_types=1);

/**
 * A worker entrypoint as an application without a framework console would write one, started
 * by the tests through WorkerLauncher.
 *
 * The envelope is read before anything else is built, the ledger is the only service built
 * before the ledger has agreed, and the schedule and the handler are built after.
 *
 * @var list<string> $argv The autoloader, the fixture scenario, then the test directory.
 */

use Yiisoft\Db\Sqlite\Connection;
use Yiisoft\Db\Sqlite\Driver;
use Yiisoft\Scheduler\Clock\SystemClock;
use Yiisoft\Scheduler\Exception\InvalidWorkerEnvelopeException;
use Yiisoft\Scheduler\Handler\CallableTaskHandler;
use Yiisoft\Scheduler\Ledger\DbLedger;
use Yiisoft\Scheduler\Schedule;
use Yiisoft\Scheduler\Tests\Support\WorkerFixture;
use Yiisoft\Scheduler\Worker\Worker;
use Yiisoft\Scheduler\Worker\WorkerEnvelope;

require $argv[1];

[, , $scenario, $dir] = $argv;

try {
    $envelope = WorkerEnvelope::read(\STDIN);
} catch (InvalidWorkerEnvelopeException $exception) {
    file_put_contents("$dir/rejected", $exception->getMessage() . "\n", \FILE_APPEND | \LOCK_EX);

    exit(Worker::EXIT_INVALID_ENVELOPE);
}

$ledger = new DbLedger(new Connection(new Driver('sqlite:' . $dir . '/ledger.sqlite')));
$worker = new Worker($ledger, new SystemClock());

exit($worker->run(
    $envelope,
    static function (string $name) use ($scenario, $dir): ?Schedule {
        $schedule = WorkerFixture::schedule($scenario, $dir);

        return $schedule->getName() === $name ? $schedule : null;
    },
    static fn(): CallableTaskHandler => new CallableTaskHandler(),
));
