<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use Yiisoft\Db\Sqlite\Connection;
use Yiisoft\Db\Sqlite\Driver;
use Yiisoft\Scheduler\Event\FailureEvent;
use Yiisoft\Scheduler\Event\PostRunEvent;
use Yiisoft\Scheduler\Exception\RuntimeException as SchedulerRuntimeException;
use Yiisoft\Scheduler\Handler\CallableTaskHandler;
use Yiisoft\Scheduler\Handler\TaskHandlerInterface;
use Yiisoft\Scheduler\Ledger\DbLedger;
use Yiisoft\Scheduler\Ledger\ExecutionIdentity;
use Yiisoft\Scheduler\Ledger\ExecutionOutcome;
use Yiisoft\Scheduler\Ledger\InMemoryLedger;
use Yiisoft\Scheduler\Ledger\LaunchFact;
use Yiisoft\Scheduler\RecurringTask;
use Yiisoft\Scheduler\Schedule;
use Yiisoft\Scheduler\Scheduler;
use Yiisoft\Scheduler\TaskContext;
use Yiisoft\Scheduler\Tests\Support\InMemoryCache;
use Yiisoft\Scheduler\Tests\Support\TestClock;
use Yiisoft\Scheduler\Tests\Support\TestLogger;
use Yiisoft\Scheduler\Tests\Support\WorkerFixture;
use Yiisoft\Scheduler\Worker\WorkerLauncher;
use DateTimeImmutable;
use DateTimeZone;

use function chmod;
use function dirname;
use function exec;
use function file;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function gc_collect_cycles;
use function glob;
use function hash;
use function is_dir;
use function microtime;
use function mkdir;
use function posix_kill;
use function rmdir;
use function sprintf;
use function str_repeat;
use function substr_count;
use function substr;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function usleep;

use const FILE_IGNORE_NEW_LINES;
use const FILE_SKIP_EMPTY_LINES;
use const PHP_BINARY;
use const PHP_OS_FAMILY;

/**
 * The scheduler starting fresh worker processes, end to end: a real planner, a real SQLite
 * ledger, and workers started from `tests/Support/worker.php` that rebuild their schedule from
 * {@see WorkerFixture}.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class WorkerProcessTest extends TestCase
{
    private string $dir;
    private ?DbLedger $ledger = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/yii-scheduler-worker-' . uniqid();
        mkdir($this->dir);
        WorkerFixture::$plannerState = null;
    }

    protected function tearDown(): void
    {
        // Lets every fixture that waits for a file go, so that nothing outlives the test.
        foreach (['release', 'stop', 'never'] as $file) {
            @file_put_contents("$this->dir/$file", '1');
        }

        // Closes the connection, which Windows needs before the file can go.
        $this->ledger = null;
        gc_collect_cycles();
        WorkerFixture::$plannerState = null;

        if (is_dir($this->dir)) {
            usleep(50_000);

            foreach (glob("$this->dir/*") ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($this->dir);
        }
    }

    public function testDueTasksRunInParallelWorkers(): void
    {
        $clock = new TestClock();
        $dispatcher = $this->dispatcher();
        $scheduler = $this->scheduler('parallel', $clock, $dispatcher);

        $scheduler->tick();
        $clock->advance('+1 minute');

        $this->assertSame(2, $scheduler->tick(true));
        $this->drain($scheduler);

        $pidA = (int) $this->read('a.pid');
        $pidB = (int) $this->read('b.pid');

        $this->assertNotSame(0, $pidA);
        $this->assertNotSame(0, $pidB);
        $this->assertNotSame($pidA, $pidB);
        $this->assertNotSame(getmypid(), $pidA);
        $this->assertFileDoesNotExist("$this->dir/a.timeout");
        $this->assertFileDoesNotExist("$this->dir/b.timeout");

        // The result cannot cross the process boundary, so the events carry null.
        $this->assertSame([null, null], $dispatcher->results);
        $this->assertSame([], $dispatcher->failures);
    }

    public function testWorkerBuildsItsOwnStateRatherThanInheritingThePlanners(): void
    {
        $clock = new TestClock();
        $scheduler = $this->scheduler('state', $clock);

        // A fork would carry this over; a fresh process starts without it.
        WorkerFixture::$plannerState = 'inherited from the planner';

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);
        $this->drain($scheduler);

        $this->assertSame('fresh', $this->read('state'));
        $this->assertNotSame((string) getmypid(), $this->read('pid'));
        $this->assertSame('state 00:01:00', $this->read('context'));

        $record = $this->ledger()->find(new ExecutionIdentity('default', 'state', $clock->now()));

        $this->assertNotNull($record);
        $this->assertSame(ExecutionOutcome::Done, $record->outcome);
        $this->assertSame(LaunchFact::Started, $record->launch);
        // Collected, and given up with what was seen of it.
        $this->assertFalse($record->holdsProcess());
        $this->assertSame(0, $record->processObservation?->exitCode);
    }

    public function testWorkerSeesTheOccurrenceInTheTimezoneOfItsTrigger(): void
    {
        $clock = new TestClock();
        $scheduler = $this->scheduler('zoned', $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);
        $this->drain($scheduler);

        // 00:01 UTC, as the trigger reads it, and not as the timestamp it travelled as.
        $this->assertSame('01:01 +01:00', $this->read('zoned'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function triggersAndPlannerTimezones(): iterable
    {
        foreach (['fixed-step', 'callback'] as $scenario) {
            foreach (['Asia/Tokyo', '+05:30', 'America/New_York'] as $timezone) {
                yield "$scenario, $timezone" => [$scenario, $timezone];
            }
        }
    }

    #[DataProvider('triggersAndPlannerTimezones')]
    public function testWorkerSeesBothDatesOfTheContextAsThePlannerDid(string $scenario, string $timezone): void
    {
        $format = 'Y-m-d\TH:i:s.uP e';
        $clock = new TestClock(new DateTimeImmutable('2026-06-01 10:00:00', new DateTimeZone($timezone)));
        $scheduler = $this->scheduler($scenario, $clock);
        $planned = [];

        // Collected in the planner, with the context the planner made for the run.
        $scheduler->getSchedules()['default']->after(static function (TaskContext $context) use (&$planned, $format): void {
            $planned[] = $context->triggeredAt->format($format) . ' | ' . $context->nextTriggerAt?->format($format);
        });

        $scheduler->tick();
        $clock->advance('+1 hour');
        $scheduler->tick(true);
        $this->drain($scheduler);

        $this->assertCount(1, $planned);
        // Both dates are there, and in the timezone of the planner.
        $this->assertSame(2, substr_count($planned[0], ' ' . $timezone));
        $this->assertSame($planned, $this->lines('dates'));
    }

    public function testRunClaimedByAnotherPlannerReachesNoListener(): void
    {
        $clock = new TestClock();
        $logger = $this->logger();
        $scheduler = $this->scheduler('state', $clock, logger: $logger);
        $before = 0;

        foreach ($scheduler->getSchedules() as $schedule) {
            $schedule->before(static function () use (&$before): void {
                ++$before;
            });
        }

        $scheduler->tick();
        $clock->advance('+1 minute');

        // Another planner reached the same occurrence first.
        $schedule = $scheduler->getSchedules()['default'];
        $identity = new ExecutionIdentity('default', 'state', $clock->now());
        $record = $this->ledger()->admit($identity, $schedule->getRevision(), $clock->now(), $clock->now()->modify('+1 hour'));
        $this->ledger()->claim($identity, $record->authority, $clock->now());

        $scheduler->tick(true);

        $this->assertFalse($scheduler->hasRunningChildren());
        $this->assertSame(0, $before);
        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('the ledger refused the claim', $logger->warnings[0]);
    }

    public function testMissingWorkerProgramIsALaunchThatNeverBegan(): void
    {
        $clock = new TestClock();
        $dispatcher = $this->dispatcher(ignore: true);
        $scheduler = $this->scheduler(
            'state',
            $clock,
            $dispatcher,
            launcher: new WorkerLauncher(["$this->dir/no-such-program"]),
        );

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);

        $this->assertFalse($scheduler->hasRunningChildren());
        $this->assertCount(1, $dispatcher->failures);
        $this->assertStringContainsString('is not an executable file', $dispatcher->failures[0]);
        $this->assertSame(
            LaunchFact::ProvenNotStarted,
            $this->ledger()->find(new ExecutionIdentity('default', 'state', $clock->now()))?->launch,
        );
    }

    public function testTaskIdTooLongForAnEnvelopeIsRefusedBeforeAnythingStarts(): void
    {
        $clock = new TestClock();
        $dispatcher = $this->dispatcher(ignore: true);
        $schedule = (new Schedule())
            ->revision(WorkerFixture::REVISION)
            ->ledger($this->ledger())
            ->stateful(new InMemoryCache())
            ->task(RecurringTask::cron('* * * * *', static fn() => null)->withId(str_repeat('x', 300)));
        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, $dispatcher, null, $this->launcher('state'));

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);

        $this->assertFalse($scheduler->hasRunningChildren());
        $this->assertCount(1, $dispatcher->failures);
        $this->assertStringContainsString('task of a worker envelope', $dispatcher->failures[0]);
    }

    public function testWorkerIsNamedAfterTheRunItHolds(): void
    {
        if ('Darwin' === PHP_OS_FAMILY) {
            self::markTestSkipped('cli_set_process_title() is not supported on macOS.');
        }

        $clock = new TestClock();
        $scheduler = $this->scheduler('title', $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);
        $this->drain($scheduler);

        $this->assertSame(
            'scheduler worker: task report of schedule default at 2026-01-01T00:01:00+00:00, attempt 1',
            $this->read('title'),
        );
    }

    public function testFailureInAWorkerIsReported(): void
    {
        $clock = new TestClock();
        $dispatcher = $this->dispatcher(ignore: true);
        $scheduler = $this->scheduler('fail', $clock, $dispatcher);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);
        $this->drain($scheduler);

        $this->assertSame(
            ['The task finished as "failed" in its worker process, which exited with code 1.'],
            $dispatcher->failures,
        );
        $this->assertSame(
            ExecutionOutcome::Failed,
            $this->ledger()->find(new ExecutionIdentity('default', 'fail', $clock->now()))?->outcome,
        );
    }

    public function testUnignoredFailureInAWorkerIsThrown(): void
    {
        $clock = new TestClock();
        $scheduler = $this->scheduler('fail', $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);

        $this->expectException(SchedulerRuntimeException::class);
        $this->expectExceptionMessage('The task finished as "failed" in its worker process, which exited with code 1.');

        $this->drain($scheduler);
    }

    public function testFailureInAWorkerDoesNotEndTheLoop(): void
    {
        $clock = new TestClock();

        $dispatcher = new class implements EventDispatcherInterface {
            public ?Scheduler $scheduler = null;
            /** @var list<string> */
            public array $failures = [];

            public function dispatch(object $event): object
            {
                // Not ignored: the loop has to cope with the failure by itself.
                if ($event instanceof FailureEvent) {
                    $this->failures[] = $event->error->getMessage();
                    $this->scheduler?->stop();
                }

                return $event;
            }
        };

        $scheduler = $this->scheduler('fail', $clock, $dispatcher);
        $dispatcher->scheduler = $scheduler;

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->run(0.01);

        $this->assertSame(
            ['The task finished as "failed" in its worker process, which exited with code 1.'],
            $dispatcher->failures,
        );
    }

    public function testWorkerGoneWithoutAnOutcomeIsAFailureAndLeavesTheRecordOpen(): void
    {
        $clock = new TestClock();
        $dispatcher = $this->dispatcher(ignore: true);
        $scheduler = $this->scheduler('die', $clock, $dispatcher);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);
        $this->drain($scheduler);

        $this->assertSame(
            ['The worker process exited with code 3 without recording an outcome.'],
            $dispatcher->failures,
        );

        $record = $this->ledger()->find(new ExecutionIdentity('default', 'die', $clock->now()));

        // An exit status is not an outcome: what became of the work is recovery's to decide.
        $this->assertNotNull($record);
        $this->assertNull($record->outcome);
        $this->assertFalse($record->holdsProcess());
        $this->assertSame(3, $record->processObservation?->exitCode);
    }

    public function testWorkerThatFailsToStartRunsNothing(): void
    {
        $clock = new TestClock();
        $dispatcher = $this->dispatcher(ignore: true);
        $scheduler = $this->scheduler(
            'state',
            $clock,
            $dispatcher,
            // Fails quietly: a worker's stderr is the planner's, and Infection stops on it.
            launcher: new WorkerLauncher([PHP_BINARY, '-r', 'exit(255);']),
        );

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);
        $this->drain($scheduler);

        $this->assertCount(1, $dispatcher->failures);
        $this->assertStringContainsString('without recording an outcome', $dispatcher->failures[0]);
        $this->assertFileDoesNotExist("$this->dir/state");

        $record = $this->ledger()->find(new ExecutionIdentity('default', 'state', $clock->now()));

        $this->assertNotNull($record);
        $this->assertNull($record->outcome);
        $this->assertFalse($record->holdsProcess());
    }

    public function testWorkerOfAChangedConfigurationRunsNothing(): void
    {
        $clock = new TestClock();
        $dispatcher = $this->dispatcher(ignore: true);

        // The planner admits under a revision the worker does not build its schedule at.
        $schedule = WorkerFixture::schedule('state', $this->dir)
            ->revision('another')
            ->ledger($this->ledger())
            ->stateful(new InMemoryCache());
        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, $dispatcher, null, $this->launcher('state'));

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);
        $this->drain($scheduler);

        $this->assertFileDoesNotExist("$this->dir/state");
        $this->assertSame(
            ['The worker process exited with code 78 without recording an outcome. The configuration it loaded is'
                . ' not the revision its run was admitted under, or has no revision named with Schedule::revision().'],
            $dispatcher->failures,
        );
    }

    public function testRunAdmittedUnderAnotherRevisionIsNotGivenToAWorker(): void
    {
        $clock = new TestClock();
        $dispatcher = $this->dispatcher(ignore: true);
        $scheduler = $this->scheduler('state', $clock, $dispatcher);

        $scheduler->tick();
        $clock->advance('+1 minute');

        // Admitted by the planner of another deployment, which did not get to start it.
        $identity = new ExecutionIdentity('default', 'state', $clock->now());
        $this->ledger()->admit($identity, 'another', $clock->now(), $clock->now()->modify('+1 hour'));

        $scheduler->tick(true);

        $this->assertFalse($scheduler->hasRunningChildren(), 'a worker would refuse it');
        $this->assertFileDoesNotExist("$this->dir/state");
        $this->assertSame(
            ['No worker is started: the run was admitted under revision "another" and the schedule is at "fixture",'
                . ' so a worker would refuse it.'],
            $dispatcher->failures,
        );

        $record = $this->ledger()->find($identity);

        // As a worker that refused it would have left it: without an outcome, for recovery.
        $this->assertNotNull($record);
        $this->assertSame('another', $record->sourceRevision);
        $this->assertSame(LaunchFact::ProvenNotStarted, $record->launch);
        $this->assertNull($record->outcome);
        $this->assertFalse($record->holdsProcess());
    }

    public function testTaskWhosePreviousRunIsStillGoingIsSkipped(): void
    {
        $clock = new TestClock();
        $scheduler = $this->scheduler('blocking', $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);

        // The first worker has to be up, or the second tick would have nothing to skip.
        $this->waitFor('runs');

        $clock->advance('+1 minute');
        $scheduler->tick(true);

        file_put_contents("$this->dir/release", '1');
        $this->drain($scheduler);

        $this->assertCount(1, $this->lines('runs'));
        $this->assertSame(
            ExecutionOutcome::Skipped,
            $this->ledger()->find(new ExecutionIdentity('default', 'blocking', $clock->now()))?->outcome,
        );
    }

    public function testProcessLimitIsKept(): void
    {
        $clock = new TestClock();
        $scheduler = $this->scheduler('limit', $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true, 1);
        $this->drain($scheduler);

        $order = $this->lines('order');
        $this->assertCount(6, $order);

        // Every run has ended before the next one starts, whatever order they came in.
        foreach ([0, 2, 4] as $index) {
            $this->assertStringStartsWith('start ', $order[$index]);
            $this->assertSame('end ' . substr($order[$index], 6), $order[$index + 1]);
        }
    }

    public function testEveryMissedRunOfACatchUpIsStartedWhileTheyQueueForOneSlot(): void
    {
        $clock = new TestClock();
        $logger = $this->logger();
        $scheduler = $this->scheduler('catch-up', $clock, logger: $logger);

        $scheduler->tick();
        $clock->advance('+3 minutes');

        $this->assertSame(3, $scheduler->tick(true, 1));
        $this->drain($scheduler);

        $this->assertSame([], $logger->warnings);
        $this->assertSame(['00:01:00', '00:02:00', '00:03:00'], $this->lines('runs'));
    }

    public function testRunTakenOverWhileItWaitedForASlotIsNotStartedHere(): void
    {
        $clock = new TestClock();
        $cache = new InMemoryCache();
        $logger = $this->logger();
        $scheduler = $this->scheduler('pair', $clock, logger: $logger, cache: $cache);

        $scheduler->tick();
        $clock->advance('+1 minute');

        // Both runs are claimed as the tick is drained, and the second one waits behind the
        // first. Another scheduler takes it over during that wait.
        $taken = [
            'time' => $clock->now()->format('U.u'),
            'status' => 'claimed',
            'owner' => 'another-host/1',
            'at' => $clock->now()->format('U.u'),
        ];
        $key = 'yii_schedule_checkpoint_' . hash('xxh3', 'default') . '_' . hash('xxh3', 'second');
        $cache->replaceOnRead($key, $taken);

        $scheduler->tick(true, 1);
        $this->drain($scheduler);

        // Starting it here too would be the second time that run happened.
        $this->assertSame(['first'], $this->lines('ran'));
        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('taken over', $logger->warnings[0]);
        $this->assertSame($taken, $cache->get($key));
    }

    public function testWorkerFailingDuringASlotWaitStillLetsTheQueuedTasksStart(): void
    {
        $clock = new TestClock();
        $scheduler = $this->scheduler('first-fails', $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');

        $error = null;

        try {
            $scheduler->tick(true, 1);
        } catch (Throwable $caught) {
            $error = $caught;
        }

        try {
            $this->drain($scheduler);
        } catch (Throwable $caught) {
            $error ??= $caught;
        }

        $this->assertInstanceOf(SchedulerRuntimeException::class, $error);
        $this->assertSame(
            'The task finished as "failed" in its worker process, which exited with code 1.',
            $error->getMessage(),
        );
        $this->assertSame(['second'], $this->lines('ran'));
        $this->assertSame(0, $scheduler->tick(true, 1));
    }

    public function testOutcomesAreReportedEvenWhenTheCheckpointCannotBeWritten(): void
    {
        $clock = new TestClock();
        $cache = new InMemoryCache();
        $events = [];
        $scheduler = $this->scheduler('ok-bad', $clock, cache: $cache);

        foreach ($scheduler->getSchedules() as $schedule) {
            $schedule
                ->after(static function ($context) use (&$events): void {
                    $events[] = 'after:' . $context->taskId;
                })
                ->onFailure(static function ($context) use (&$events): void {
                    $events[] = 'failure:' . $context->taskId;
                });
        }

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);

        $cache->failWrites();

        $error = null;
        $deadline = microtime(true) + 15;

        while ($scheduler->hasRunningChildren() && microtime(true) < $deadline) {
            try {
                $scheduler->reapChildren();
            } catch (Throwable $caught) {
                $error ??= $caught;
            }

            usleep(10_000);
        }

        $this->assertContains('after:ok', $events);
        $this->assertContains('failure:bad', $events);
        $this->assertNotNull($error);
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testShutdownStopsEveryWorkerWhenOutcomesAndTheirLogFail(): void
    {
        $clock = new TestClock();
        $cache = new InMemoryCache();
        $logger = $this->logger();
        $scheduler = $this->scheduler('shutdown', $clock, logger: $logger, cache: $cache);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);

        // Both are up, and the second is past the point where it stops listening for SIGTERM.
        $this->waitFor('quick');
        $this->waitFor('stubborn');
        usleep(100_000);

        $stubborn = (int) $this->read('stubborn');
        $this->assertNotSame(0, $stubborn);

        $cache->failWrites();
        $logger->failing = true;
        $scheduler->stop();

        $error = null;

        try {
            $scheduler->run(0.01);
        } catch (Throwable $caught) {
            $error = $caught;
        }

        $this->assertFalse($scheduler->hasRunningChildren());
        $this->assertFalse(posix_kill($stubborn, 0));
        $this->assertInstanceOf(SchedulerRuntimeException::class, $error);
        $this->assertStringContainsString('Unable to persist the checkpoint', $error->getMessage());
    }

    #[RequiresPhpExtension('posix')]
    public function testRunStillGoingWhenItsWindowRunsOutIsHandedOutAgain(): void
    {
        $clock = new TestClock();
        $cache = new InMemoryCache();
        $first = $this->scheduler('slow', $clock, cache: $cache);

        foreach ($first->getSchedules() as $schedule) {
            $schedule->reclaimAfter(10);
        }

        $dir = $this->dir;
        $taker = (new Schedule('fleet'))
            ->stateful($cache)
            ->reclaimAfter(10)
            ->task(
                RecurringTask::cron('* * * * *', static function () use ($dir): void {
                    file_put_contents("$dir/again", 'ran');
                })->withId('slow'),
            );

        $first->tick();
        $clock->advance('+1 minute');
        $first->tick(true);

        $this->waitFor('running');
        $running = (int) $this->read('running');

        // Past the window, and short of the next run of the task.
        $clock->advance('+11 seconds');

        (new Scheduler([$taker], new CallableTaskHandler(), $clock))->tick();

        $this->assertTrue(posix_kill($running, 0));
        $this->assertFileExists("$this->dir/again");

        file_put_contents("$this->dir/stop", '1');
        $this->drain($first);
    }

    #[RequiresPhpExtension('posix')]
    public function testWorkerOutlivesAPlannerThatDiedAndRecordsItsOutcome(): void
    {
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';

        // A file, not a pipe: the worker inherits it and would keep a pipe open.
        exec(
            sprintf(
                '%s %s %s %s > %s 2>&1',
                escapeshellarg(PHP_BINARY),
                escapeshellarg(__DIR__ . '/Support/dying-planner.php'),
                escapeshellarg($autoload),
                escapeshellarg($this->dir),
                escapeshellarg($this->dir . '/planner.log'),
            ),
            result_code: $code,
        );

        $this->assertSame(137, $code, (string) @file_get_contents($this->dir . '/planner.log'));

        $this->waitFor('runs');
        $worker = (int) $this->read('runs');
        $this->assertTrue(posix_kill($worker, 0), 'The worker died with its planner.');

        file_put_contents("$this->dir/release", '1');

        $deadline = microtime(true) + 15;

        $alive = static fn(int $pid): bool => posix_kill($pid, 0);

        while ($alive($worker) && microtime(true) < $deadline) {
            usleep(10_000);
        }

        $record = $this->ledger()->find(
            new ExecutionIdentity('default', 'blocking', new DateTimeImmutable('2026-01-01 00:01:00+00:00')),
        );

        $this->assertNotNull($record);
        $this->assertSame(ExecutionOutcome::Done, $record->outcome);
        $this->assertTrue($record->holdsProcess());
        $this->assertSame($worker, $record->process?->pid);
    }

    public function testAListenerFailingAfterTheClaimLeavesNoClaimBehind(): void
    {
        $clock = new TestClock();
        $scheduler = $this->scheduler('state', $clock);

        foreach ($scheduler->getSchedules() as $schedule) {
            $schedule->before(static function (): void {
                throw new SchedulerRuntimeException('The listener failed.');
            });
        }

        $scheduler->tick();
        $clock->advance('+1 minute');

        try {
            $scheduler->tick(true);
            $this->fail('The failure of the listener is the tick\'s to report.');
        } catch (SchedulerRuntimeException $error) {
            $this->assertSame('The listener failed.', $error->getMessage());
        }

        $record = $this->ledger()->find(new ExecutionIdentity('default', 'state', $clock->now()));

        $this->assertFalse($scheduler->hasRunningChildren());
        $this->assertNotNull($record);
        $this->assertSame(LaunchFact::ProvenNotStarted, $record->launch);
        $this->assertSame(ExecutionOutcome::Failed, $record->outcome);
    }

    public function testAWorkerWhoseRunWasGivenToAnotherAttemptSettlesNothing(): void
    {
        $clock = new TestClock();
        $logger = $this->logger();
        $dispatcher = $this->dispatcher();
        $scheduler = $this->scheduler('blocking', $clock, $dispatcher, $logger);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);
        $this->waitFor('runs');

        // Recovery gives the execution to another attempt while the worker is still at it.
        $identity = new ExecutionIdentity('default', 'blocking', $clock->now());
        $record = $this->ledger()->find($identity);
        $this->assertNotNull($record);
        $this->assertTrue($this->ledger()->reauthorize($identity, $record->authority, $clock->now())->isAccepted());

        file_put_contents("$this->dir/release", '1');
        $this->drain($scheduler);

        $this->assertSame([], $dispatcher->results);
        $this->assertSame([], $dispatcher->failures);
        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('given to another attempt', $logger->warnings[0]);
        $this->assertNull($this->ledger()->find($identity)?->outcome, 'the replacement is not written over');
    }

    public function testASkipIsNotWrittenOverARunAnotherPlannerHasClaimed(): void
    {
        $clock = new TestClock();
        $scheduler = $this->scheduler('blocking', $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);
        $this->waitFor('runs');

        // The next occurrence is due while the first still runs, and another planner has
        // claimed it by the time this one comes to skip it.
        $clock->advance('+1 minute');
        $schedule = $scheduler->getSchedules()['default'];
        $identity = new ExecutionIdentity('default', 'blocking', $clock->now());
        $record = $this->ledger()->admit($identity, $schedule->getRevision(), $clock->now(), $clock->now()->modify('+1 hour'));
        $this->ledger()->claim($identity, $record->authority, $clock->now());

        $scheduler->tick(true);

        file_put_contents("$this->dir/release", '1');
        $this->drain($scheduler);

        $this->assertNull($this->ledger()->find($identity)?->outcome);
    }

    public function testATaskRunHereIsSettledInTheLedgerWithoutCountingAsAWorker(): void
    {
        $clock = new TestClock();
        $scheduler = $this->scheduler('state', $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');

        // Not concurrent, so the task runs in this process although the schedule has a ledger.
        $this->assertSame(1, $scheduler->tick());

        $record = $this->ledger()->find(new ExecutionIdentity('default', 'state', $clock->now()));

        $this->assertNotNull($record);
        $this->assertSame(ExecutionOutcome::Done, $record->outcome);
        $this->assertSame(LaunchFact::ProvenNotStarted, $record->launch);
        $this->assertFalse($record->holdsProcess());
        $this->assertSame([], $this->ledger()->unresolved('default', 10));
    }

    public function testWorkTheLedgerSaysIsDoneIsNotDoneAgainHere(): void
    {
        $clock = new TestClock();
        $scheduler = $this->scheduler('state', $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');

        // Made and written to the ledger by a tick that could not write the checkpoint after.
        $schedule = $scheduler->getSchedules()['default'];
        $identity = new ExecutionIdentity('default', 'state', $clock->now());
        $record = $this->ledger()->admit($identity, $schedule->getRevision(), $clock->now(), $clock->now()->modify('+1 hour'));
        $this->ledger()->claim($identity, $record->authority, $clock->now());
        $this->ledger()->recordOutcome($identity, $record->authority, ExecutionOutcome::Done, $clock->now());

        $this->assertSame(0, $scheduler->tick());
        $this->assertSame(0, $scheduler->tick(), 'and the schedule has moved past it');
    }

    public function testALedgerKeptInMemoryHasItsTasksRunHere(): void
    {
        $clock = new TestClock();
        $logger = $this->logger();
        $ledger = new InMemoryLedger();
        $schedule = WorkerFixture::schedule('state', $this->dir)->ledger($ledger)->stateful(new InMemoryCache());
        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, null, $logger, $this->launcher('state'));

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);

        $this->assertFalse($scheduler->hasRunningChildren(), 'a worker would find the ledger empty');
        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('one kept in memory', $logger->warnings[0]);
        $this->assertSame(
            ExecutionOutcome::Done,
            $ledger->find(new ExecutionIdentity('default', 'state', $clock->now()))?->outcome,
        );
    }

    public function testAScheduleWithoutANamedRevisionHasItsTasksRunHere(): void
    {
        $clock = new TestClock();
        $logger = $this->logger();
        $handler = new class implements TaskHandlerInterface {
            /** @var list<mixed> */
            public array $handled = [];

            public function handle(mixed $task, TaskContext $context): mixed
            {
                $this->handled[] = $task;

                return null;
            }
        };

        // Two deployments of one schedule. The code behind the command may have changed from
        // one to the other, and the revision worked out from the tasks is the same for both.
        $deployed = static fn(): Schedule => (new Schedule())->task(RecurringTask::cron('* * * * *', 'app:report'));
        $this->assertSame($deployed()->getRevision(), $deployed()->getRevision());

        $schedule = $deployed()->ledger($this->ledger())->stateful(new InMemoryCache());
        $scheduler = new Scheduler([$schedule], $handler, $clock, null, $logger, $this->launcher('state'));

        $scheduler->tick();

        foreach ([1, 2] as $_) {
            $clock->advance('+1 minute');
            $this->assertSame(1, $scheduler->tick(true));
            $this->assertFalse($scheduler->hasRunningChildren(), 'a worker of another deployment would run it');
        }

        $this->assertSame(['app:report', 'app:report'], $handler->handled);
        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('Name the deployment with Schedule::revision()', $logger->warnings[0]);

        $record = $this->ledger()->find(new ExecutionIdentity('default', $schedule->tasks()[0]->getId(), $clock->now()));

        $this->assertNotNull($record);
        $this->assertSame(ExecutionOutcome::Done, $record->outcome);
        $this->assertSame(LaunchFact::ProvenNotStarted, $record->launch);
    }

    public function testARelativeWorkerProgramIsLookedForWhereTheWorkerIsStarted(): void
    {
        if ('Windows' === PHP_OS_FAMILY) {
            $this->markTestSkipped('The program is a shell script.');
        }

        file_put_contents("$this->dir/worker.sh", "#!/bin/sh\nexit 0\n");
        chmod("$this->dir/worker.sh", 0o755);

        $handle = (new WorkerLauncher(['./worker.sh'], $this->dir))->launch();

        $this->assertGreaterThan(0, $handle->pid);

        $deadline = microtime(true) + 5;

        while (null === $handle->poll() && microtime(true) < $deadline) {
            usleep(10_000);
        }
    }

    private function scheduler(
        string $scenario,
        TestClock $clock,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
        ?InMemoryCache $cache = null,
        ?WorkerLauncher $launcher = null,
    ): Scheduler {
        $schedule = WorkerFixture::schedule($scenario, $this->dir)
            ->ledger($this->ledger())
            ->stateful($cache ?? new InMemoryCache());

        return new Scheduler(
            [$schedule],
            new CallableTaskHandler(),
            $clock,
            $dispatcher,
            $logger,
            $launcher ?? $this->launcher($scenario),
        );
    }

    private function launcher(string $scenario): WorkerLauncher
    {
        return new WorkerLauncher([
            PHP_BINARY,
            __DIR__ . '/Support/worker.php',
            dirname(__DIR__) . '/vendor/autoload.php',
            $scenario,
            $this->dir,
        ]);
    }

    private function ledger(): DbLedger
    {
        if (null === $this->ledger) {
            $this->ledger = new DbLedger(new Connection(new Driver('sqlite:' . $this->dir . '/ledger.sqlite')));
            $this->ledger->createTable();
        }

        return $this->ledger;
    }

    private function drain(Scheduler $scheduler, float $seconds = 15): void
    {
        $deadline = microtime(true) + $seconds;

        while ($scheduler->hasRunningChildren() && microtime(true) < $deadline) {
            $scheduler->reapChildren();
            usleep(10_000);
        }

        $this->assertFalse($scheduler->hasRunningChildren(), 'A worker did not finish in time.');
    }

    private function waitFor(string $file): void
    {
        $deadline = microtime(true) + 15;

        while (!file_exists("$this->dir/$file") && microtime(true) < $deadline) {
            usleep(10_000);
        }

        $this->assertFileExists("$this->dir/$file");
    }

    private function read(string $file): string
    {
        $this->assertFileExists("$this->dir/$file");

        return trim((string) file_get_contents("$this->dir/$file"));
    }

    /**
     * @return list<string>
     */
    private function lines(string $file): array
    {
        if (!file_exists("$this->dir/$file")) {
            return [];
        }

        return file("$this->dir/$file", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    }

    /**
     * @return EventDispatcherInterface&object{results: list<mixed>, failures: list<string>}
     */
    private function dispatcher(bool $ignore = false): EventDispatcherInterface
    {
        return new class ($ignore) implements EventDispatcherInterface {
            /** @var list<mixed> */
            public array $results = [];
            /** @var list<string> */
            public array $failures = [];

            public function __construct(private readonly bool $ignore) {}

            public function dispatch(object $event): object
            {
                if ($event instanceof PostRunEvent) {
                    $this->results[] = $event->result;
                }

                if ($event instanceof FailureEvent) {
                    $this->failures[] = $event->error->getMessage();

                    if ($this->ignore) {
                        $event->ignore();
                    }
                }

                return $event;
            }
        };
    }

    private function logger(): TestLogger
    {
        return new TestLogger();
    }
}
