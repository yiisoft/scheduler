<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Support;

use RuntimeException;
use Yiisoft\Scheduler\RecurringTask;
use Yiisoft\Scheduler\Schedule;
use Yiisoft\Scheduler\TaskContext;

use function cli_get_process_title;
use function file_exists;
use function file_put_contents;
use function getmypid;
use function microtime;
use function pcntl_signal;
use function usleep;

use const FILE_APPEND;
use const LOCK_EX;
use const SIG_IGN;
use const SIGTERM;

/**
 * Schedules that a test and the worker processes it starts both build, from this one file.
 *
 * A worker rebuilds its schedule rather than inheriting it, and runs a task only when the
 * schedule it built reads the same as the one the planner admitted the run under. Closures
 * are identified by where they are written, so the planner and its workers have to take them
 * from the same lines: these.
 */
final class WorkerFixture
{
    /**
     * Set by a test in the planner, and never in a worker: a worker that sees it inherited the
     * planner's memory, which is what a fresh process must not do.
     */
    public static ?string $plannerState = null;

    public static function schedule(string $scenario, string $dir): Schedule
    {
        $wait = static function (string $file, float $seconds = 15) use ($dir): void {
            $deadline = microtime(true) + $seconds;

            while (!file_exists("$dir/$file") && microtime(true) < $deadline) {
                usleep(10_000);
            }
        };

        $log = static function (string $file, string $line) use ($dir): void {
            file_put_contents("$dir/$file", $line . "\n", FILE_APPEND | LOCK_EX);
        };

        return match ($scenario) {
            // Each waits for the other to have started; run one after another, the first would
            // time out waiting for the second.
            'parallel' => (new Schedule())->task(
                RecurringTask::cron('* * * * *', static function () use ($log, $wait, $dir): void {
                    $log('a.pid', (string) getmypid());
                    $wait('b.pid', 10);
                    file_exists("$dir/b.pid") || $log('a.timeout', '1');
                })->withId('a'),
                RecurringTask::cron('* * * * *', static function () use ($log, $wait, $dir): void {
                    $log('b.pid', (string) getmypid());
                    $wait('a.pid', 10);
                    file_exists("$dir/a.pid") || $log('b.timeout', '1');
                })->withId('b'),
            ),
            'state' => (new Schedule())->task(
                RecurringTask::cron('* * * * *', static function (TaskContext $context) use ($log): void {
                    $log('state', self::$plannerState ?? 'fresh');
                    $log('pid', (string) getmypid());
                    $log('context', $context->taskId . ' ' . $context->triggeredAt->format('H:i:s'));
                })->withId('state'),
            ),
            'zoned' => (new Schedule())->task(
                RecurringTask::cron('* * * * *', static function (TaskContext $context) use ($log): void {
                    $log('zoned', $context->triggeredAt->format('H:i P'));
                }, 'Europe/Skopje')->withId('zoned'),
            ),
            'title' => (new Schedule())->task(
                RecurringTask::cron('* * * * *', static function () use ($log): void {
                    $log('title', (string) cli_get_process_title());
                })->withId('report'),
            ),
            'fail' => (new Schedule())->task(
                RecurringTask::cron('* * * * *', static function (): void {
                    throw new RuntimeException('Task failed.');
                })->withId('fail'),
            ),
            'die' => (new Schedule())->task(
                RecurringTask::cron('* * * * *', static function (): void {
                    // Gone before it can say how it went, the way a worker that crashes is.
                    exit(3);
                })->withId('die'),
            ),
            'blocking' => (new Schedule())->task(
                RecurringTask::cron('* * * * *', static function () use ($log, $wait): void {
                    $log('runs', (string) getmypid());
                    $wait('release', 10);
                })->withId('blocking'),
            ),
            'limit' => (new Schedule())->task(
                RecurringTask::cron('* * * * *', static function () use ($log): void {
                    $log('order', 'start a');
                    usleep(100_000);
                    $log('order', 'end a');
                })->withId('a'),
                RecurringTask::cron('* * * * *', static function () use ($log): void {
                    $log('order', 'start b');
                    usleep(100_000);
                    $log('order', 'end b');
                })->withId('b'),
                RecurringTask::cron('* * * * *', static function () use ($log): void {
                    $log('order', 'start c');
                    usleep(100_000);
                    $log('order', 'end c');
                })->withId('c'),
            ),
            'catch-up' => (new Schedule())->task(
                RecurringTask::every(60, static function (TaskContext $context) use ($log): void {
                    $log('runs', $context->triggeredAt->format('H:i:s'));
                })->withId('minute'),
            ),
            'pair' => (new Schedule())->task(
                RecurringTask::cron('* * * * *', static function () use ($log): void {
                    $log('ran', 'first');
                })->withId('first'),
                RecurringTask::cron('* * * * *', static function () use ($log): void {
                    $log('ran', 'second');
                })->withId('second'),
            ),
            'first-fails' => (new Schedule())->task(
                RecurringTask::every(60, static function (): void {
                    throw new RuntimeException('first failed');
                })->withId('first'),
                RecurringTask::every(60, static function () use ($log): void {
                    $log('ran', 'second');
                })->withId('second'),
            ),
            'ok-bad' => (new Schedule())->task(
                RecurringTask::every(60, static fn() => null)->withId('ok'),
                RecurringTask::every(60, static function (): void {
                    throw new RuntimeException('boom');
                })->withId('bad'),
            ),
            'shutdown' => (new Schedule('shutdown'))->task(
                RecurringTask::cron('* * * * *', static function () use ($log): void {
                    $log('quick', (string) getmypid());
                })->withId('quick'),
                RecurringTask::cron('* * * * *', static function () use ($log, $wait): void {
                    // Deaf to the stop request, so only SIGKILL ends it.
                    pcntl_signal(SIGTERM, SIG_IGN);
                    $log('stubborn', (string) getmypid());
                    $wait('never', 30);
                })->withId('stubborn'),
            ),
            'slow' => (new Schedule('fleet'))->task(
                RecurringTask::cron('* * * * *', static function () use ($log, $wait): void {
                    $log('running', (string) getmypid());
                    $wait('stop', 15);
                })->withId('slow'),
            ),
            default => throw new RuntimeException('No such worker fixture: ' . $scenario),
        };
    }
}
