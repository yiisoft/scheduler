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
use Throwable;
use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\Exception\RuntimeException as SchedulerRuntimeException;
use Yiisoft\Scheduler\Lock\MutexLock;
use Yiisoft\Scheduler\Tests\Support\InMemoryMutex;
use RuntimeException;

use function date_default_timezone_get;
use function date_default_timezone_set;
use function is_string;
use function sprintf;

use const FILE_APPEND;
use const FILE_IGNORE_NEW_LINES;
use const FILE_SKIP_EMPTY_LINES;
use const LOCK_EX;
use const SIGKILL;
use const SIGTERM;
use const SIG_DFL;
use const SIG_IGN;
use const PHP_OS_FAMILY;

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
    public function testEveryMissedRunOfACatchUpIsStartedWhileTheyQueueForOneSlot(): void
    {
        // Concurrent generation claims all three missed runs before starting any of them, and
        // they share the one record. Mistaking the earlier two for runs some other scheduler
        // took over loses the whole backlog but its last run, while the tick still reports
        // three.
        $clock = new TestClock();
        $cache = new InMemoryCache();

        $schedule = (new Schedule())->stateful($cache)->task(
            RecurringTask::every(60, static fn() => null)->withId('minute'),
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
        $clock->advance('+3 minutes');

        $this->assertSame(3, $scheduler->tick(true, 1));

        while ($scheduler->hasRunningChildren()) {
            $scheduler->reapChildren();
            usleep(10_000);
        }

        $this->assertSame([], $logger->warnings);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testRunTakenOverWhileItWaitedForASlotIsNotStartedByThisScheduler(): void
    {
        $clock = new TestClock();
        $cache = new InMemoryCache();

        $first = RecurringTask::cron('* * * * *', static fn() => null)->withId('first');
        $second = RecurringTask::cron('* * * * *', static fn() => null)->withId('second');
        $schedule = (new Schedule())->stateful($cache)->task($first, $second);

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
        $clock->advance('+1 minute');

        // Both runs are claimed as the tick is drained, and the second one waits behind the
        // first. Another scheduler takes it over during that wait.
        $taken = [
            'time' => $clock->now()->format('U.u'),
            'status' => 'claimed',
            'owner' => 'another-host/1',
            'at' => $clock->now()->format('U.u'),
        ];
        $key = 'yii_schedule_checkpoint_' . hash('xxh3', 'default') . '_' . hash('xxh3', $second->getId());
        $cache->replaceOnRead($key, $taken);

        $scheduler->tick(true);

        while ($scheduler->hasRunningChildren()) {
            $scheduler->reapChildren();
            usleep(10_000);
        }

        // Starting it here too would be the second time that run happened.
        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('taken over', $logger->warnings[0]);

        // And the scheduler that lost it does not get to say anything about it either.
        $this->assertSame($taken, $cache->get($key));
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

        // The tick writes down which process is planning the schedule before it plans anything;
        // that write is let through so that the one this test is about is the one refused.
        $cache->failWritesAfter(1);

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

    #[RequiresPhpExtension('pcntl')]
    public function testForkedTaskFailureDoesNotEndTheLoop(): void
    {
        $clock = new TestClock();

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function (): void {
                throw new RuntimeException('Task failed.');
            }),
        );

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

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, $dispatcher);
        $dispatcher->scheduler = $scheduler;

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->run(0.01);

        $this->assertSame(['The task process exited with code 1.'], $dispatcher->failures);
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

    #[RequiresPhpExtension('pcntl')]
    public function testConcurrentTickRunsDueTasksInParallel(): void
    {
        $clock = new TestClock();
        $dir = sys_get_temp_dir() . '/yii-scheduler-test-' . uniqid();
        mkdir($dir);

        // Each task waits for the other to have started; run one after another,
        // the first would time out waiting for the second.
        $waitForPeer = static function (string $own, string $peer) use ($dir): void {
            file_put_contents("$dir/$own.pid", (string) getmypid());

            $deadline = microtime(true) + 10;

            while (!file_exists("$dir/$peer.pid")) {
                if (microtime(true) > $deadline) {
                    file_put_contents("$dir/$own.timeout", '1');

                    return;
                }

                usleep(10_000);
            }
        };

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function () use ($waitForPeer): void {
                $waitForPeer('a', 'b');
            }),
            RecurringTask::cron('* * * * *', static function () use ($waitForPeer): void {
                $waitForPeer('b', 'a');
            }),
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

        try {
            $scheduler->tick();
            $clock->advance('+1 minute');

            $this->assertSame(2, $scheduler->tick(true));

            $deadline = microtime(true) + 15;
            while ($scheduler->hasRunningChildren() && microtime(true) < $deadline) {
                $scheduler->reapChildren();
                usleep(10_000);
            }

            $pidA = file_exists("$dir/a.pid") ? (int) file_get_contents("$dir/a.pid") : null;
            $pidB = file_exists("$dir/b.pid") ? (int) file_get_contents("$dir/b.pid") : null;

            $this->assertNotNull($pidA);
            $this->assertNotNull($pidB);
            $this->assertNotSame($pidA, $pidB);
            $this->assertNotSame(getmypid(), $pidA);
            $this->assertNotSame(getmypid(), $pidB);
            $this->assertFileDoesNotExist("$dir/a.timeout");
            $this->assertFileDoesNotExist("$dir/b.timeout");

            // The result cannot cross the process boundary, so the events carry null.
            $this->assertSame([null, null], $dispatcher->results);
        } finally {
            array_map(unlink(...), glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    public function testConcurrentTickNamesTheTaskProcessAfterTheTask(): void
    {
        if ('Darwin' === PHP_OS_FAMILY) {
            self::markTestSkipped('cli_set_process_title() is not supported on macOS.');
        }

        $clock = new TestClock();
        $dir = sys_get_temp_dir() . '/yii-scheduler-test-' . uniqid();
        mkdir($dir);

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function () use ($dir): void {
                file_put_contents("$dir/title", (string) cli_get_process_title());
            })->withId('report'),
        );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        try {
            $scheduler->tick();
            $clock->advance('+1 minute');

            $this->assertSame(1, $scheduler->tick(true));

            $deadline = microtime(true) + 15;
            while ($scheduler->hasRunningChildren() && microtime(true) < $deadline) {
                $scheduler->reapChildren();
                usleep(10_000);
            }

            $this->assertFileExists("$dir/title", 'The task process did not finish in time.');
            $this->assertSame('task report of schedule default', file_get_contents("$dir/title"));
        } finally {
            array_map(unlink(...), glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    public function testConcurrentTickReportsChildFailure(): void
    {
        $clock = new TestClock();

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function (): void {
                throw new RuntimeException('Task failed.');
            }),
        );

        $dispatcher = new class implements EventDispatcherInterface {
            /** @var list<string> */
            public array $failures = [];

            public function dispatch(object $event): object
            {
                if ($event instanceof FailureEvent) {
                    $this->failures[] = $event->error->getMessage();
                    $event->ignore();
                }

                return $event;
            }
        };

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, $dispatcher);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);

        while ($scheduler->hasRunningChildren()) {
            $scheduler->reapChildren();
            usleep(10_000);
        }

        $this->assertSame(['The task process exited with code 1.'], $dispatcher->failures);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testConcurrentTickThrowsUnignoredChildFailure(): void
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
        $scheduler->tick(true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The task process exited with code 1.');

        while ($scheduler->hasRunningChildren()) {
            $scheduler->reapChildren();
            usleep(10_000);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    public function testConcurrentTickSkipsATaskWhosePreviousRunIsStillRunning(): void
    {
        $clock = new TestClock();
        $dir = sys_get_temp_dir() . '/yii-scheduler-test-' . uniqid();
        mkdir($dir);

        // Runs until released, so the second due time arrives while the first run is still on.
        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function () use ($dir): void {
                file_put_contents("$dir/runs", getmypid() . "\n", FILE_APPEND | LOCK_EX);

                $deadline = microtime(true) + 10;

                while (!file_exists("$dir/release") && microtime(true) < $deadline) {
                    usleep(10_000);
                }
            }),
        );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        try {
            $scheduler->tick();
            $clock->advance('+1 minute');
            $scheduler->tick(true);

            // The first child has to be up, or the second tick would have nothing to skip.
            $deadline = microtime(true) + 10;
            while (!file_exists("$dir/runs") && microtime(true) < $deadline) {
                usleep(10_000);
            }

            $clock->advance('+1 minute');
            $scheduler->tick(true);

            file_put_contents("$dir/release", '1');

            $deadline = microtime(true) + 15;
            while ($scheduler->hasRunningChildren() && microtime(true) < $deadline) {
                $scheduler->reapChildren();
                usleep(10_000);
            }

            $this->assertFalse($scheduler->hasRunningChildren());
            $this->assertCount(1, file("$dir/runs", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
        } finally {
            array_map(unlink(...), glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testForkedTaskDoesNotInheritTheParentsSignalHandlers(): void
    {
        $clock = new TestClock();
        $dir = sys_get_temp_dir() . '/yii-scheduler-test-' . uniqid();
        mkdir($dir);

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function () use ($dir): void {
                file_put_contents("$dir/pid", (string) getmypid());

                $deadline = microtime(true) + 15;

                while (microtime(true) < $deadline) {
                    usleep(10_000);
                }
            }),
        );

        $dispatcher = new class implements EventDispatcherInterface {
            /** @var list<string> */
            public array $failures = [];

            public function dispatch(object $event): object
            {
                if ($event instanceof FailureEvent) {
                    $this->failures[] = $event->error->getMessage();
                    $event->ignore();
                }

                return $event;
            }
        };

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, $dispatcher);

        // The daemon handles SIGTERM itself; forked without a reset, the child would inherit
        // that handler and quietly ignore the stop request a shutdown sends it.
        $asyncSignals = pcntl_async_signals();
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, static function (): void {});

        try {
            $scheduler->tick();
            $clock->advance('+1 minute');
            $scheduler->tick(true);

            $deadline = microtime(true) + 10;
            while (!file_exists("$dir/pid") && microtime(true) < $deadline) {
                usleep(10_000);
            }

            $pid = (int) file_get_contents("$dir/pid");
            $this->assertNotSame(0, $pid);

            posix_kill($pid, SIGTERM);

            $deadline = microtime(true) + 10;
            while ($scheduler->hasRunningChildren() && microtime(true) < $deadline) {
                $scheduler->reapChildren();
                usleep(10_000);
            }

            if ($scheduler->hasRunningChildren()) {
                posix_kill($pid, SIGKILL);
                $this->fail('The forked task ignored SIGTERM.');
            }

            $this->assertSame(
                [sprintf('The task process was terminated by signal %d.', SIGTERM)],
                $dispatcher->failures,
            );
        } finally {
            pcntl_signal(SIGTERM, SIG_DFL);
            pcntl_async_signals($asyncSignals);
            array_map(unlink(...), glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    public function testConcurrentTickKeepsToTheProcessLimit(): void
    {
        $clock = new TestClock();
        $dir = sys_get_temp_dir() . '/yii-scheduler-test-' . uniqid();
        mkdir($dir);

        // Each run brackets itself in the log, so two running at once would interleave.
        $record = static function (string $marker) use ($dir): void {
            file_put_contents("$dir/order", $marker . "\n", FILE_APPEND | LOCK_EX);
        };

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function () use ($record): void {
                $record('start a');
                usleep(100_000);
                $record('end a');
            }),
            RecurringTask::cron('* * * * *', static function () use ($record): void {
                $record('start b');
                usleep(100_000);
                $record('end b');
            }),
            RecurringTask::cron('* * * * *', static function () use ($record): void {
                $record('start c');
                usleep(100_000);
                $record('end c');
            }),
        );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        try {
            $scheduler->tick();
            $clock->advance('+1 minute');
            $scheduler->tick(true, 1);

            $deadline = microtime(true) + 15;
            while ($scheduler->hasRunningChildren() && microtime(true) < $deadline) {
                $scheduler->reapChildren();
                usleep(10_000);
            }

            $this->assertFalse($scheduler->hasRunningChildren());

            $order = file("$dir/order", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $this->assertCount(6, $order);

            // Every run has ended before the next one starts, whatever order they came in.
            foreach ([0, 2, 4] as $index) {
                $this->assertStringStartsWith('start ', $order[$index]);
                $this->assertSame('end ' . substr($order[$index], 6), $order[$index + 1]);
            }
        } finally {
            array_map(unlink(...), glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    public function testForkedTaskDoesNotRunTheParentsShutdownSequence(): void
    {
        $clock = new TestClock();
        $marker = sys_get_temp_dir() . '/yii-scheduler-teardown-' . uniqid();

        // Stands in for whatever the daemon holds open across the fork - a connection, say,
        // whose destructor would say goodbye to the server the parent is still talking to.
        $shared = new class ($marker) {
            public function __construct(private readonly string $path) {}

            public function __destruct()
            {
                file_put_contents($this->path, "destructed\n", FILE_APPEND);
            }
        };

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', static function () use ($shared): void {
                // Only to carry the object across the fork.
                unset($shared);
            }),
        );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        try {
            $scheduler->tick();
            $clock->advance('+1 minute');
            $scheduler->tick(true);

            $deadline = microtime(true) + 15;
            while ($scheduler->hasRunningChildren() && microtime(true) < $deadline) {
                $scheduler->reapChildren();
                usleep(10_000);
            }

            $this->assertFalse($scheduler->hasRunningChildren());
            $this->assertFileDoesNotExist($marker);

            // It does run where it belongs, in the process that owns the object - which is
            // what makes the check above more than a statement about this destructor.
            unset($scheduler, $schedule, $shared);

            $this->assertFileExists($marker);
        } finally {
            if (file_exists($marker)) {
                unlink($marker);
            }
        }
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

        // Each process is given a body of its own here, where a deployed application has one
        // body in every process. The revision says what the test cannot: that they are one.
        $schedule = static fn(callable $run): Schedule => (new Schedule('workers'))
            ->stateful($cache)
            ->revision('one-release')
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

    /**
     * A shutdown that cannot record what became of one child still has to stop the rest of
     * them: a task process left behind outlives the daemon that forked it.
     */
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testShutdownStopsEveryChildWhenAnOutcomeCannotBeRecorded(): void
    {
        $dir = sys_get_temp_dir() . '/yii-scheduler-test-' . uniqid();
        mkdir($dir);

        $cache = new InMemoryCache();
        $clock = new TestClock();

        $schedule = (new Schedule('shutdown'))
            ->stateful($cache)
            ->task(
                RecurringTask::cron('* * * * *', static function () use ($dir): void {
                    file_put_contents("$dir/quick", (string) getmypid());
                })->withId('quick'),
                RecurringTask::cron('* * * * *', static function () use ($dir): void {
                    // Deaf to the stop request, so it is still there when the outcome of the
                    // first child cannot be written, and only SIGKILL ends it.
                    pcntl_signal(SIGTERM, SIG_IGN);
                    file_put_contents("$dir/stubborn", (string) getmypid());

                    $deadline = microtime(true) + 30;

                    while (microtime(true) < $deadline) {
                        usleep(10_000);
                    }
                })->withId('stubborn'),
            );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        try {
            $scheduler->tick();
            $clock->advance('+1 minute');
            $scheduler->tick(true);

            // Both children are up and past the point where the second one stops listening
            // for SIGTERM, so the shutdown has something to fail at and something to kill.
            $deadline = microtime(true) + 15;

            while (
                (!file_exists("$dir/quick") || !file_exists("$dir/stubborn"))
                && microtime(true) < $deadline
            ) {
                usleep(10_000);
            }

            $this->assertFileExists("$dir/quick");
            $this->assertFileExists("$dir/stubborn");

            $stubborn = (int) file_get_contents("$dir/stubborn");
            $this->assertNotSame(0, $stubborn);

            // From here the outcome of every child is unwritable, the first one's included.
            $cache->failWrites();
            $scheduler->stop();

            $error = null;

            try {
                $scheduler->run(0.01);
            } catch (SchedulerRuntimeException $caught) {
                $error = $caught;
            }

            $this->assertFalse($scheduler->hasRunningChildren());
            // Killed and collected, rather than left behind by a shutdown that gave up at the
            // first outcome it could not record.
            $this->assertFalse(posix_kill($stubborn, 0));
            $this->assertNotNull($error);
            $this->assertStringContainsString('Unable to persist the checkpoint', $error->getMessage());
        } finally {
            array_map(unlink(...), glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }

    /**
     * The same shutdown with the log destination gone as well. The second outcome that cannot
     * be written is logged rather than thrown, so a logger that fails there used to end the
     * collection loop with a child still running, and reported the log destination instead of
     * the write that failed.
     */
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testShutdownStopsEveryChildWhenTheLogOfAnUnrecordedOutcomeFailsToo(): void
    {
        $dir = sys_get_temp_dir() . '/yii-scheduler-test-' . uniqid();
        mkdir($dir);

        $cache = new InMemoryCache();
        $clock = new TestClock();

        $quick = static fn(string $id): callable => static function () use ($dir, $id): void {
            file_put_contents("$dir/$id", (string) getmypid());
        };

        $schedule = (new Schedule('shutdown'))
            ->stateful($cache)
            ->task(
                // Two of them, so the second outcome that cannot be written reaches the log
                // while the third child is still running.
                RecurringTask::cron('* * * * *', $quick('first'))->withId('first'),
                RecurringTask::cron('* * * * *', $quick('second'))->withId('second'),
                RecurringTask::cron('* * * * *', static function () use ($dir): void {
                    // Deaf to the stop request, so only SIGKILL ends it.
                    pcntl_signal(SIGTERM, SIG_IGN);
                    file_put_contents("$dir/stubborn", (string) getmypid());

                    $deadline = microtime(true) + 30;

                    while (microtime(true) < $deadline) {
                        usleep(10_000);
                    }
                })->withId('stubborn'),
            );

        $logger = new class extends AbstractLogger {
            public bool $failing = false;

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if ($this->failing && LogLevel::ERROR === $level) {
                    throw new RuntimeException('The log destination is gone.');
                }
            }
        };

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, null, $logger);

        try {
            $scheduler->tick();
            $clock->advance('+1 minute');
            $scheduler->tick(true, 3);

            $deadline = microtime(true) + 15;

            while (
                (!file_exists("$dir/first") || !file_exists("$dir/second") || !file_exists("$dir/stubborn"))
                && microtime(true) < $deadline
            ) {
                usleep(10_000);
            }

            $this->assertFileExists("$dir/first");
            $this->assertFileExists("$dir/second");
            $this->assertFileExists("$dir/stubborn");

            $stubborn = (int) file_get_contents("$dir/stubborn");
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
            $this->assertNotNull($error);
            // The write that failed, not the log of it.
            $this->assertInstanceOf(SchedulerRuntimeException::class, $error);
            $this->assertStringContainsString('Unable to persist the checkpoint', $error->getMessage());
        } finally {
            array_map(unlink(...), glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }

    /**
     * The window bounds every claim, one whose process is alive and still making the run
     * included, so a run that outlasts it is handed out again and the task runs a second
     * time. That is what the readme promises, and it is covered here through the public
     * scheduler rather than through the generator alone.
     */
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testRunStillGoingWhenItsWindowRunsOutIsHandedOutAgain(): void
    {
        $dir = sys_get_temp_dir() . '/yii-scheduler-test-' . uniqid();
        mkdir($dir);

        $cache = new InMemoryCache();
        $clock = new TestClock();

        $holder = (new Schedule('fleet'))
            ->stateful($cache)
            ->revision('one-release')
            ->reclaimAfter(10)
            ->task(
                RecurringTask::cron('* * * * *', static function () use ($dir): void {
                    file_put_contents("$dir/running", (string) getmypid());

                    $deadline = microtime(true) + 15;

                    while (!file_exists("$dir/stop") && microtime(true) < $deadline) {
                        usleep(10_000);
                    }
                })->withId('slow'),
            );

        // The same task to the schedule, by the identifier both are keyed under and the
        // revision both were built from, and a body that only says it ran.
        $taker = (new Schedule('fleet'))
            ->stateful($cache)
            ->revision('one-release')
            ->reclaimAfter(10)
            ->task(
                RecurringTask::cron('* * * * *', static function () use ($dir): void {
                    file_put_contents("$dir/again", 'ran');
                })->withId('slow'),
            );

        $first = new Scheduler([$holder], new CallableTaskHandler(), $clock);

        try {
            $first->tick();
            $clock->advance('+1 minute');
            $first->tick(true);

            $deadline = microtime(true) + 15;

            while (!file_exists("$dir/running") && microtime(true) < $deadline) {
                usleep(10_000);
            }

            $this->assertFileExists("$dir/running");

            $running = (int) file_get_contents("$dir/running");

            // Past the window, and short of the next run of the task, so the only run the
            // second scheduler can emit is the one the first is still making.
            $clock->advance('+11 seconds');

            $second = new Scheduler([$taker], new CallableTaskHandler(), $clock);
            $second->tick();

            $this->assertTrue(posix_kill($running, 0));
            $this->assertFileExists("$dir/again");
        } finally {
            file_put_contents("$dir/stop", '');

            $deadline = microtime(true) + 15;

            while ($first->hasRunningChildren() && microtime(true) < $deadline) {
                $first->reapChildren();
                usleep(10_000);
            }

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

    #[RequiresPhpExtension('pcntl')]
    public function testChildFailingDuringSlotWaitStillStartsRemainingQueuedTasks(): void
    {
        $clock = new TestClock();
        $file = tempnam(sys_get_temp_dir(), 'yii-scheduler-test-');
        $this->assertIsString($file);

        $schedule = (new Schedule())
            ->stateful(new InMemoryCache())
            ->task(
                RecurringTask::every(60, static function (): void {
                    throw new RuntimeException('first failed');
                })->withId('first'),
                RecurringTask::every(60, static function () use ($file): void {
                    file_put_contents($file, 'ran');
                })->withId('second'),
            );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        try {
            $scheduler->tick();
            $clock->advance('+1 minute');

            $error = null;

            try {
                $scheduler->tick(true, 1);
            } catch (Throwable $caught) {
                $error = $caught;
            }

            while ($scheduler->hasRunningChildren()) {
                $scheduler->reapChildren();
                usleep(10_000);
            }

            $this->assertInstanceOf(SchedulerRuntimeException::class, $error);
            $this->assertSame('The task process exited with code 1.', $error->getMessage());
            $this->assertSame('ran', file_get_contents($file));
            $this->assertSame(0, $scheduler->tick(true, 1));
        } finally {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    #[RequiresPhpExtension('pcntl')]
    public function testChildOutcomeNotificationsAndFailureArePreservedWhenCheckpointWriteFails(): void
    {
        $clock = new TestClock();
        $cache = new InMemoryCache();
        $events = [];

        $schedule = (new Schedule())
            ->stateful($cache)
            ->after(static function (TaskContext $context) use (&$events): void {
                $events[] = 'after:' . $context->taskId;
            })
            ->onFailure(static function (TaskContext $context) use (&$events): void {
                $events[] = 'failure:' . $context->taskId;
            })
            ->task(
                RecurringTask::every(60, static fn() => null)->withId('ok'),
                RecurringTask::every(60, static function (): void {
                    throw new RuntimeException('boom');
                })->withId('bad'),
            );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);

        $cache->failWrites();

        $error = null;

        try {
            while ($scheduler->hasRunningChildren()) {
                $scheduler->reapChildren();
                usleep(10_000);
            }
        } catch (Throwable $caught) {
            $error = $caught;
        }

        while ($scheduler->hasRunningChildren()) {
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
