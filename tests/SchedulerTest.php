<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Yiisoft\Scheduler\Event\FailureEvent;
use Yiisoft\Scheduler\Event\PostRunEvent;
use Yiisoft\Scheduler\Event\PreRunEvent;
use Yiisoft\Scheduler\Handler\CallableTaskHandler;
use Yiisoft\Scheduler\RecurringTask;
use Yiisoft\Scheduler\Schedule;
use Yiisoft\Scheduler\Scheduler;
use Yiisoft\Scheduler\TaskContext;
use Yiisoft\Scheduler\Tests\Support\FileCache;
use Yiisoft\Scheduler\Tests\Support\InMemoryCache;
use Yiisoft\Scheduler\Tests\Support\TestClock;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Stringable;
use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\Exception\RuntimeException as SchedulerRuntimeException;
use Yiisoft\Scheduler\Lock\MutexLock;
use Yiisoft\Scheduler\Tests\Support\InMemoryMutex;
use Yiisoft\Scheduler\Worker\WorkerLauncher;
use RuntimeException;

use function date_default_timezone_get;
use function date_default_timezone_set;
use function is_string;

use const FILE_APPEND;
use const FILE_IGNORE_NEW_LINES;
use const FILE_SKIP_EMPTY_LINES;
use const SIGKILL;

final class SchedulerTest extends TestCase
{
    public function testDueTaskRuns(): void
    {
        $clock = new TestClock();
        $ran = [];

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                $ran[] = 'hit';
            }),
        );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        $this->assertSame(0, $scheduler->tick());

        $clock->advance('+1 minute');
        $this->assertSame(1, $scheduler->tick());
        $this->assertSame(['hit'], $ran);
    }

    public function testTaskRunsOncePerDueDate(): void
    {
        $clock = new TestClock();
        $ran = 0;

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                ++$ran;
            }),
        );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick();
        $scheduler->tick();

        $this->assertSame(1, $ran);
    }

    public function testMissedRunsAreCaughtUp(): void
    {
        $clock = new TestClock();
        $ran = 0;

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                ++$ran;
            }),
        );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        $scheduler->tick();
        $clock->advance('+3 minutes');
        $scheduler->tick();

        $this->assertSame(3, $ran);
    }

    public function testProcessOnlyLastMissedRun(): void
    {
        $clock = new TestClock();
        $ran = 0;

        $schedule = (new Schedule())
            ->processOnlyLastMissedRun()
            ->task(
                RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                    ++$ran;
                }),
            );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        $scheduler->tick();
        $clock->advance('+3 minutes');
        $scheduler->tick();

        $this->assertSame(1, $ran);
    }

    public function testStatefulScheduleResumesAcrossProcesses(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $ran = 0;

        $buildScheduler = static function () use ($cache, $clock, &$ran): Scheduler {
            $schedule = (new Schedule())
                ->stateful($cache)
                ->task(
                    RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                        ++$ran;
                    }),
                );

            return new Scheduler([$schedule], new CallableTaskHandler(), $clock);
        };

        $scheduler = $buildScheduler();
        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick();

        // The first process dies; a new one resumes from the persisted checkpoint.
        $scheduler = $buildScheduler();
        $clock->advance('+1 minute');
        $scheduler->tick();

        $this->assertSame(2, $ran);
    }

    public function testCronExpressionKeepsItsTimezoneWhenResumedFromACheckpoint(): void
    {
        $default = date_default_timezone_get();
        date_default_timezone_set('Europe/Moscow');

        try {
            $cache = new InMemoryCache();
            $clock = new TestClock(new DateTimeImmutable('2026-01-01 00:00:30'));
            $ran = [];

            $task = RecurringTask::cron('0 5 * * *', static function (TaskContext $context) use (&$ran): void {
                $ran[] = $context->triggeredAt->format('c');
            });

            // Every tick is a separate process, so all but the first resume from the checkpoint.
            for ($minute = 0; $minute < 24 * 60; ++$minute) {
                $schedule = (new Schedule())->stateful($cache)->task($task);
                (new Scheduler([$schedule], new CallableTaskHandler(), $clock))->tick();
                $clock->advance('+1 minute');
            }

            $this->assertSame(['2026-01-01T05:00:00+03:00'], $ran);
        } finally {
            date_default_timezone_set($default);
        }
    }

    public function testPreRunEventCancelsTheRun(): void
    {
        $clock = new TestClock();
        $ran = 0;

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                ++$ran;
            }),
        );

        $dispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                if ($event instanceof PreRunEvent) {
                    $event->cancel();
                }

                return $event;
            }
        };

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, $dispatcher);

        $clock->advance('+1 minute');
        $scheduler->tick();

        $this->assertSame(0, $ran);
    }

    public function testPostRunEventReceivesTheResult(): void
    {
        $clock = new TestClock();
        $results = [];

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static fn(): string => 'done'),
        );

        $dispatcher = new class implements EventDispatcherInterface {
            /** @var list<mixed> */
            public array $results = [];

            public function dispatch(object $event): object
            {
                if ($event instanceof PostRunEvent) {
                    $this->results[] = $event->result;
                }

                return $event;
            }
        };

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, $dispatcher);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick();

        $this->assertSame(['done'], $dispatcher->results);
    }

    public function testFailureIsRethrownUnlessIgnored(): void
    {
        $clock = new TestClock();

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function (): void {
                throw new RuntimeException('Task failed.');
            }),
        );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Task failed.');

        $scheduler->tick();
    }

    public function testFailureDoesNotKeepTheTasksBehindItFromRunning(): void
    {
        $clock = new TestClock();
        $ran = 0;

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function (): void {
                throw new RuntimeException('Task failed.');
            }),
            RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                ++$ran;
            }),
        );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');

        try {
            $scheduler->tick();
            $this->fail('The task failure was not reported.');
        } catch (RuntimeException $error) {
            $this->assertSame('Task failed.', $error->getMessage());
        }

        $this->assertSame(1, $ran);
    }

    public function testFailuresAfterTheFirstAreLogged(): void
    {
        $clock = new TestClock();

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function (): void {
                throw new RuntimeException('First failed.');
            }),
            RecurringTask::cron('* * * * *', static function (): void {
                throw new RuntimeException('Second failed.');
            }),
        );

        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $errors = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (LogLevel::ERROR === $level) {
                    $error = $context['error'] ?? '';
                    $this->errors[] = is_string($error) ? $error : '';
                }
            }
        };

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, null, $logger);

        $scheduler->tick();
        $clock->advance('+1 minute');

        try {
            $scheduler->tick();
            $this->fail('The task failure was not reported.');
        } catch (RuntimeException $error) {
            $this->assertSame('First failed.', $error->getMessage());
        }

        $this->assertSame(['Second failed.'], $logger->errors);
    }

    public function testFailedRunIsNotRepeatedByTheNextProcess(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $failed = 0;
        $ran = 0;

        $tasks = [
            RecurringTask::cron('* * * * *', static function () use (&$failed): void {
                ++$failed;

                throw new RuntimeException('Task failed.');
            }),
            RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                ++$ran;
            }),
        ];

        // Every tick is a separate process, as a "* * * * * php yii schedule:run" entry is.
        for ($minute = 0; $minute <= 3; ++$minute) {
            $schedule = (new Schedule())->stateful($cache)->task(...$tasks);

            try {
                (new Scheduler([$schedule], new CallableTaskHandler(), $clock))->tick();
            } catch (RuntimeException) {
            }

            $clock->advance('+1 minute');
        }

        $this->assertSame(3, $failed);
        $this->assertSame(3, $ran);
    }

    public function testFailingScheduleDoesNotKeepTheOtherSchedulesFromRunning(): void
    {
        [$scheduler, $dispatcher] = $this->schedulerWithAnUnreadableFirstSchedule();

        try {
            $scheduler->tick();
            $this->fail('The unreadable checkpoint was not reported.');
        } catch (SchedulerRuntimeException $error) {
            $this->assertStringContainsString('"first"', $error->getMessage());
        }

        $this->assertSame(['second'], $dispatcher->started);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testFailingScheduleDoesNotKeepTheOtherSchedulesFromRunningConcurrently(): void
    {
        [$scheduler, $dispatcher] = $this->schedulerWithAnUnreadableFirstSchedule();

        try {
            $scheduler->tick(true);
            $this->fail('The unreadable checkpoint was not reported.');
        } catch (SchedulerRuntimeException $error) {
            $this->assertStringContainsString('"first"', $error->getMessage());
        }

        $this->assertSame(['second'], $dispatcher->started);
    }

    public function testConcurrentTickWithoutAWorkerLauncherRunsTheTasksHereAndSaysSoOnce(): void
    {
        $clock = new TestClock();
        $pids = [];

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function () use (&$pids): void {
                $pids[] = getmypid();
            }),
        );

        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (LogLevel::WARNING === $level) {
                    $this->warnings[] = (string) $message;
                }
            }
        };

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, null, $logger);
        $scheduler->tick();

        foreach ([1, 2] as $_) {
            $clock->advance('+1 minute');
            $this->assertSame(1, $scheduler->tick(true));
        }

        $this->assertFalse($scheduler->hasRunningChildren());
        $this->assertSame([getmypid(), getmypid()], $pids);
        $this->assertSame(
            ['Running due tasks one after another: no worker command is configured to start them in processes of their own.'],
            $logger->warnings,
        );
    }

    public function testConcurrentTickOfAScheduleWithoutALedgerRunsItsTasksHereAndSaysSoOnce(): void
    {
        $clock = new TestClock();
        $pids = [];

        $schedule = (new Schedule('plain'))->task(
            RecurringTask::cron('* * * * *', static function () use (&$pids): void {
                $pids[] = getmypid();
            }),
        );

        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (LogLevel::WARNING === $level) {
                    $this->warnings[] = (string) $message;
                }
            }
        };

        // A launcher that would fail loudly if anything were launched with it.
        $scheduler = new Scheduler(
            [$schedule],
            new CallableTaskHandler(),
            $clock,
            null,
            $logger,
            new WorkerLauncher(['/nonexistent/worker']),
        );
        $scheduler->tick();

        foreach ([1, 2] as $_) {
            $clock->advance('+1 minute');
            $this->assertSame(1, $scheduler->tick(true));
        }

        $this->assertFalse($scheduler->hasRunningChildren());
        $this->assertSame([getmypid(), getmypid()], $pids);
        $this->assertSame(
            ['Running the tasks of schedule "plain" one after another: a worker process needs a ledger it can read'
                . ' from a process of its own to check its run against, and the schedule has none.'],
            $logger->warnings,
        );
    }

    public function testIgnoredFailureLetsTheSchedulerContinue(): void
    {
        $clock = new TestClock();
        $ran = 0;

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function (): void {
                throw new RuntimeException('Task failed.');
            }),
            RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                ++$ran;
            }),
        );

        $dispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                if ($event instanceof FailureEvent) {
                    $event->ignore();
                }

                return $event;
            }
        };

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, $dispatcher);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $this->assertSame(2, $scheduler->tick());
        $this->assertSame(1, $ran);
    }

    public function testScheduleListeners(): void
    {
        $clock = new TestClock();
        $calls = [];

        $schedule = (new Schedule())
            ->before(static function () use (&$calls): void {
                $calls[] = 'before';
            })
            ->after(static function () use (&$calls): void {
                $calls[] = 'after';
            })
            ->task(
                RecurringTask::cron('* * * * *', static fn() => null),
            );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick();

        $this->assertSame(['before', 'after'], $calls);
    }

    public function testDuplicateTaskIdIsRejected(): void
    {
        $task = RecurringTask::cron('* * * * *', 'cache:clear');

        $schedule = new Schedule();

        $this->expectException(LogicException::class);

        $schedule->task($task, $task);
    }

    public function testLockedScheduleIsSkipped(): void
    {
        $clock = new TestClock();
        $mutex = new InMemoryMutex();
        $ran = 0;

        $schedule = (new Schedule())
            ->lock(new MutexLock($mutex))
            ->task(
                RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                    ++$ran;
                }),
            );

        // Another process holds the schedule mutex.
        $mutex->forceLock();

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $this->assertSame(0, $scheduler->tick());
        $this->assertSame(0, $ran);
    }

    public function testMissedRunsAreCaughtUpAcrossProcesses(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $ran = 0;

        $buildScheduler = static function () use ($cache, $clock, &$ran): Scheduler {
            $schedule = (new Schedule())
                ->stateful($cache)
                ->task(
                    RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                        ++$ran;
                    }),
                );

            return new Scheduler([$schedule], new CallableTaskHandler(), $clock);
        };

        // First process ticks once, then is down for three minutes.
        $buildScheduler()->tick();

        $clock->advance('+3 minutes');

        // A new process resumes from the persisted checkpoint and catches up every missed run.
        $buildScheduler()->tick();

        $this->assertSame(3, $ran);
    }

    public function testTasksSharingADueTimeAreNotReRunAfterARestart(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $ran = [];

        $buildScheduler = static function () use ($cache, $clock, &$ran): Scheduler {
            $schedule = (new Schedule())
                ->stateful($cache)
                ->task(
                    RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                        $ran[] = 'A';
                    }),
                    RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                        $ran[] = 'B';
                    }),
                    RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                        $ran[] = 'C';
                    }),
                );

            return new Scheduler([$schedule], new CallableTaskHandler(), $clock);
        };

        $buildScheduler()->tick();

        $clock->advance('+1 minute');
        $buildScheduler()->tick();

        // A fresh process with nothing newly due must not replay the runs of the shared due time.
        $this->assertSame(0, $buildScheduler()->tick());
        $this->assertSame(['A', 'B', 'C'], $ran);
    }

    public function testStandbyProcessDoesNotReplayRunsHandledByTheLockHolder(): void
    {
        $cache = new InMemoryCache();
        $mutex = new InMemoryMutex();
        $clock = new TestClock();
        $ran = 0;

        $buildScheduler = static function () use ($cache, $mutex, $clock, &$ran): Scheduler {
            $schedule = (new Schedule())
                ->stateful($cache)
                ->lock(new MutexLock($mutex))
                ->task(
                    RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                        ++$ran;
                    }),
                );

            return new Scheduler([$schedule], new CallableTaskHandler(), $clock);
        };

        $primary = $buildScheduler();
        $standby = $buildScheduler();

        $primary->tick();
        $standby->tick();

        // The primary wins the mutex for four minutes in a row.
        for ($minute = 0; $minute < 4; ++$minute) {
            $clock->advance('+1 minute');
            $primary->tick();
        }

        $this->assertSame(4, $ran);

        // The standby takes over: only the newly due minute is its to run.
        $clock->advance('+1 minute');

        $this->assertSame(1, $standby->tick());
        $this->assertSame(5, $ran);
    }

    public function testRunIsNotHandedOutWhenItsClaimCannotBePersisted(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();

        $schedule = (new Schedule())
            ->stateful($cache)
            ->task(
                RecurringTask::cron('* * * * *', static function (): void {
                    throw new RuntimeException('Task failed.');
                }),
            );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $cache->failWrites();

        // A run is claimed before it is handed out, so a checkpoint that cannot be written stops
        // the task from running at all rather than letting it run unrecorded and be repeated.
        $this->expectException(SchedulerRuntimeException::class);
        $this->expectExceptionMessage('Unable to persist the checkpoint');

        $scheduler->tick();
    }

    public function testMutexIsReleasedWhenTheCheckpointCannotBeRead(): void
    {
        $cache = new InMemoryCache();
        $mutex = new InMemoryMutex();

        $schedule = (new Schedule())
            ->stateful($cache)
            ->lock(new MutexLock($mutex))
            ->task(RecurringTask::cron('* * * * *', static fn() => null));

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), new TestClock());

        $cache->set('yii_schedule_checkpoint_default', 'garbage');

        try {
            $scheduler->tick();
            $this->fail('The unreadable checkpoint was not reported.');
        } catch (SchedulerRuntimeException $error) {
            $this->assertStringContainsString('unexpected payload', $error->getMessage());
        }

        $this->assertTrue($mutex->acquire());
    }

    public function testDuplicateScheduleNameIsRejected(): void
    {
        $clock = new TestClock();

        $first = (new Schedule())->task(RecurringTask::cron('* * * * *', 'app:first'));
        $second = (new Schedule())->task(RecurringTask::cron('* * * * *', 'app:second'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('default');

        new Scheduler([$first, $second], new CallableTaskHandler(), $clock);
    }

    public function testSchedulesWithDistinctNamesAreBothKept(): void
    {
        $clock = new TestClock();
        $ran = [];

        $first = (new Schedule('first'))->task(
            RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                $ran[] = 'first';
            }),
        );
        $second = (new Schedule('second'))->task(
            RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                $ran[] = 'second';
            }),
        );

        $scheduler = new Scheduler([$first, $second], new CallableTaskHandler(), $clock);

        $this->assertCount(2, $scheduler->getSchedules());

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick();

        $this->assertSame(['first', 'second'], $ran);
    }

    public function testCancelledRunSkipsTheScheduleListeners(): void
    {
        $clock = new TestClock();
        $calls = [];

        $schedule = (new Schedule())
            ->before(static function () use (&$calls): void {
                $calls[] = 'before';
            })
            ->after(static function () use (&$calls): void {
                $calls[] = 'after';
            })
            ->task(
                RecurringTask::cron('* * * * *', static fn() => null),
            );

        $dispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                if ($event instanceof PreRunEvent) {
                    $event->cancel();
                }

                return $event;
            }
        };

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, $dispatcher);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick();

        $this->assertSame([], $calls);
    }

    public function testStopRequestedBeforeTheLoopStartsIsHonoured(): void
    {
        $clock = new TestClock();
        $ran = 0;
        /** @var Scheduler|null $scheduler */
        $scheduler = null;

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function () use (&$ran, &$scheduler): void {
                ++$ran;
                $scheduler?->stop();
            }),
        );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');

        // A signal handled between the handler registration and the loop must not be lost.
        $scheduler->stop();
        $scheduler->run(0.0);

        $this->assertSame(0, $ran);
    }

    public function testLoopCanBeRunAgainAfterItWasStopped(): void
    {
        $clock = new TestClock();
        $ran = 0;
        /** @var Scheduler|null $scheduler */
        $scheduler = null;

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function () use (&$ran, &$scheduler): void {
                ++$ran;
                $scheduler?->stop();
            }),
        );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->run(0.01, false);

        $clock->advance('+1 minute');
        $scheduler->run(0.01, false);

        $this->assertSame(2, $ran);
    }

    public function testNextRunDateIsNullWithoutTasks(): void
    {
        $scheduler = new Scheduler([new Schedule()], new CallableTaskHandler(), new TestClock());

        $this->assertNull($scheduler->nextRunDate());
    }

    public function testTaskFailureDoesNotEndTheLoop(): void
    {
        $clock = new TestClock();
        /** @var Scheduler|null $scheduler */
        $scheduler = null;

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function (): void {
                throw new RuntimeException('Task failed.');
            }),
            RecurringTask::cron('* * * * *', static function () use (&$scheduler): void {
                $scheduler?->stop();
            }),
        );

        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $errors = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (LogLevel::ERROR === $level) {
                    $error = $context['error'] ?? '';
                    $this->errors[] = is_string($error) ? $error : '';
                }
            }
        };

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, null, $logger);

        $scheduler->tick();
        $clock->advance('+1 minute');

        // The task behind the failing one stops the loop, which it only gets to do if the
        // failure was not thrown out of it.
        $scheduler->run(0.01, false);

        $this->assertSame(['Task failed.'], $logger->errors);
    }

    public function testTaskFailureIsThrownAgainOnceTheLoopHasEnded(): void
    {
        $clock = new TestClock();
        /** @var Scheduler|null $scheduler */
        $scheduler = null;
        /** @var bool $fail */
        $fail = false;

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function () use (&$scheduler, &$fail): void {
                $scheduler?->stop();

                if ($fail) {
                    throw new RuntimeException('Task failed.');
                }
            }),
        );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->run(0.01, false);

        $fail = true;
        $clock->advance('+1 minute');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Task failed.');

        $scheduler->tick();
    }

    public function testNextRunDateReflectsTheSoonestPendingRun(): void
    {
        $clock = new TestClock();

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static fn() => null),
        );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        $next = $scheduler->nextRunDate();

        $this->assertNotNull($next);
        $this->assertSame('2026-01-01 00:01:00', $next->format('Y-m-d H:i:s'));

        $clock->advance('+1 minute');
        $scheduler->tick();

        $next = $scheduler->nextRunDate();

        $this->assertNotNull($next);
        $this->assertSame('2026-01-01 00:02:00', $next->format('Y-m-d H:i:s'));
    }

    /**
     * A daemon that forks workers of its own, each running a scheduler. A worker claims a run
     * and dies holding it, and the run has to be free again as soon as that worker is
     * collected - not at the end of the reclaim window, which is an hour away here.
     *
     * The parent claims a run of its own first, so a claim identity carried over the fork
     * would name the parent: a process that is still very much alive.
     */
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testClaimOfAForkedWorkerIsFreedOnceThatWorkerIsGone(): void
    {
        $dir = sys_get_temp_dir() . '/yii-scheduler-test-' . uniqid();
        mkdir($dir);

        $cache = new FileCache($dir);
        $clock = new TestClock();

        $schedule = static fn(callable $run): Schedule => (new Schedule('workers'))
            ->stateful($cache)
            ->reclaimAfter(3600)
            ->task(RecurringTask::cron('* * * * *', $run)->withId('work'));

        try {
            $ran = 0;
            $parent = new Scheduler(
                [$schedule(static function () use (&$ran): void {
                    ++$ran;
                })],
                new CallableTaskHandler(),
                $clock,
            );

            $parent->tick();
            $clock->advance('+1 minute');
            $parent->tick();

            // The claim of this run is what leaves the parent's own identity behind.
            $this->assertSame(1, $ran);

            $clock->advance('+1 minute');

            $pid = pcntl_fork();

            if (0 === $pid) {
                $worker = new Scheduler(
                    [$schedule(static function (): void {
                        // Killed rather than exited: PHPUnit's shutdown has no business
                        // running here, and a worker that dies mid-run is the case at hand.
                        posix_kill((int) getmypid(), SIGKILL);
                        usleep(5_000_000);
                    })],
                    new CallableTaskHandler(),
                    $clock,
                );

                $worker->tick();

                posix_kill((int) getmypid(), SIGKILL);
            }

            $this->assertNotSame(-1, $pid);
            $this->assertSame($pid, pcntl_waitpid($pid, $status));

            $recovered = 0;
            $next = new Scheduler(
                [$schedule(static function () use (&$recovered): void {
                    ++$recovered;
                })],
                new CallableTaskHandler(),
                $clock,
            );

            $next->tick();

            $this->assertSame(1, $recovered);
        } finally {
            array_map(unlink(...), glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testCrashBeforeStartingQueuedCatchUpRunsRecoversEveryMissedRun(): void
    {
        $clock = new TestClock();
        $dir = sys_get_temp_dir() . '/yii-scheduler-test-' . uniqid();
        mkdir($dir);

        $cache = new FileCache($dir);
        $schedule = (new Schedule())
            ->stateful($cache)
            ->task(
                RecurringTask::every(60, static function (TaskContext $context) use ($dir): void {
                    file_put_contents("$dir/runs", $context->triggeredAt->format('H:i:s') . "\n", FILE_APPEND);
                })->withId('minute'),
            );
        $handler = new CallableTaskHandler();

        try {
            (new Scheduler([$schedule], $handler, $clock))->tick();
            $clock->advance('+3 minutes');

            $pid = pcntl_fork();

            if (0 === $pid) {
                $schedule->before(static function (): void {
                    posix_kill((int) getmypid(), SIGKILL);
                });
                (new Scheduler([$schedule], $handler, $clock))->tick(true, 1);
                posix_kill((int) getmypid(), SIGKILL);
            }

            $this->assertNotSame(-1, $pid);
            pcntl_waitpid($pid, $status);
            $this->assertTrue(pcntl_wifsignaled($status));

            $this->assertSame(3, (new Scheduler([$schedule], $handler, $clock))->tick());
            $this->assertSame(
                ['00:01:00', '00:02:00', '00:03:00'],
                file("$dir/runs", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [],
            );
        } finally {
            array_map(unlink(...), glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }

    /**
     * Two schedules with a due task each, the first of which cannot read its checkpoint. The
     * dispatcher records the schedules whose task got as far as its pre-run event and cancels
     * the run, so nothing is forked.
     *
     * @return array{Scheduler, object{started: list<string>}}
     */
    private function schedulerWithAnUnreadableFirstSchedule(): array
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();

        $dispatcher = new class implements EventDispatcherInterface {
            /** @var list<string> */
            public array $started = [];

            public function dispatch(object $event): object
            {
                if ($event instanceof PreRunEvent) {
                    $this->started[] = $event->context->scheduleName;
                    $event->cancel();
                }

                return $event;
            }
        };

        $scheduler = new Scheduler(
            [
                (new Schedule('first'))->stateful($cache)->task(RecurringTask::cron('* * * * *', static fn() => null)),
                (new Schedule('second'))->task(RecurringTask::cron('* * * * *', static fn() => null)),
            ],
            new CallableTaskHandler(),
            $clock,
            $dispatcher,
        );

        $scheduler->tick();
        $clock->advance('+1 minute');
        $cache->set('yii_schedule_checkpoint_first', 'garbage');

        return [$scheduler, $dispatcher];
    }
}
