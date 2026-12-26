<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests;

use ArrayObject;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use RuntimeException;
use Throwable;
use Yiisoft\Scheduler\Clock\SystemClock;
use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\Generator\Checkpoint;
use Yiisoft\Scheduler\Generator\OwnershipStatus;
use Yiisoft\Scheduler\Generator\ProcessOwner;
use Yiisoft\Scheduler\Generator\ScheduleOwnership;
use Yiisoft\Scheduler\Generator\TaskGenerator;
use Yiisoft\Scheduler\Handler\CallableTaskHandler;
use Yiisoft\Scheduler\RecurringTask;
use Yiisoft\Scheduler\Schedule;
use Yiisoft\Scheduler\Scheduler;
use Yiisoft\Scheduler\Lock\FileLock;
use Yiisoft\Scheduler\Lock\MutexLock;
use Yiisoft\Scheduler\Tests\Support\CountingLock;
use Yiisoft\Scheduler\Tests\Support\InMemoryCache;
use Yiisoft\Scheduler\Tests\Support\InMemoryMutex;
use Yiisoft\Scheduler\Tests\Support\RecordingLogger;
use Yiisoft\Scheduler\TaskContext;
use Yiisoft\Scheduler\TaskStatus;
use Yiisoft\Scheduler\Tests\Support\TestClock;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_filter;
use function array_map;
use function array_slice;
use function array_values;
use function function_exists;
use function getmypid;
use function hash;
use function in_array;
use function is_array;
use function sleep;
use function sprintf;
use function str_contains;

use const SIG_DFL;
use const SIGALRM;
use const SIGKILL;

/**
 * What a scheduler does about a schedule being one process's to plan.
 *
 * Nothing is planned or handed out before the schedule has been taken on, and a process that is
 * done with it hands it back for the next one.
 */
final class ScheduleOwnerTest extends TestCase
{
    public function testAScheduleAnotherProcessIsPlanningRunsNothingHere(): void
    {
        $log = self::log();
        $cache = new InMemoryCache();
        $clock = new TestClock();

        $scheduler = $this->scheduler($cache, $clock, $log);
        $scheduler->tick();
        $clock->advance('+1 minute');

        // The run due now is due to whoever is planning the schedule, which is not this process.
        $this->plantOwner($cache, 'default', 'elsewhere/1', $this->at('+1 minute'));

        $this->assertSame(0, $scheduler->tick());
        $this->assertSame([], $log->getArrayCopy());
        $this->assertNull($scheduler->nextRunDate());
    }

    public function testATickHandsTheScheduleBackWhenItIsOver(): void
    {
        $log = self::log();
        $cache = new InMemoryCache();
        $clock = new TestClock();

        $scheduler = $this->scheduler($cache, $clock, $log);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick();

        $this->assertSame(['task'], $log->getArrayCopy());
        $this->assertNull($cache->get(ScheduleOwnership::keyFor('default')));
    }

    /**
     * Asking when the next run is due is not planning. An application that only looks dates up
     * would otherwise hold the schedule for as long as it lives and keep the scheduler out.
     */
    public function testAskingForTheNextRunDateLeavesTheScheduleFree(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();

        $scheduler = $this->scheduler($cache, $clock, self::log());

        $this->assertEquals($clock->now()->modify('+1 minute'), $scheduler->nextRunDate());
        $this->assertNull($cache->get(ScheduleOwnership::keyFor('default')));
    }

    public function testAskingForTheNextRunDateLeavesAPlannerItsSchedule(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();

        $schedule = (new Schedule())
            ->stateful($cache)
            ->task(RecurringTask::cron('* * * * *', static fn() => null));

        $generator = new TaskGenerator($schedule, $clock);
        $this->drain($generator);

        $this->assertNotNull($generator->getNextRunDate());

        /** @var mixed $record */
        $record = $cache->get(ScheduleOwnership::keyFor('default'));

        $this->assertIsArray($record);
        $this->assertSame(ProcessOwner::current(), $record['owner'] ?? null);
    }

    public function testALoopKeepsTheScheduleUntilItEnds(): void
    {
        $log = self::log();
        $cache = new InMemoryCache();
        $clock = new TestClock();
        /** @var Scheduler|null $scheduler */
        $scheduler = null;

        $schedule = (new Schedule())
            ->stateful($cache)
            ->task(RecurringTask::cron('* * * * *', static function () use ($cache, $log, &$scheduler): void {
                /** @var mixed $record */
                $record = $cache->get(ScheduleOwnership::keyFor('default'));
                $log[] = is_array($record) && ProcessOwner::current() === ($record['owner'] ?? null)
                    ? 'held'
                    : 'free';

                $scheduler?->stop();
            }));

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->run(0.01, false);

        $this->assertSame(['held'], $log->getArrayCopy(), 'the loop holds the schedule while it runs');
        $this->assertNull($cache->get(ScheduleOwnership::keyFor('default')), 'handed back once the loop ended');
    }

    /**
     * A planner with nothing due for a long while is still heard from inside the owner
     * replacement window, which is all a process that cannot ask about it has to go by.
     */
    public function testALoopWithNothingDueWakesUpToSayItIsStillThere(): void
    {
        if (!function_exists('pcntl_alarm')) {
            $this->markTestSkipped('Ending a loop that overslept needs ext-pcntl.');
        }

        $cache = new InMemoryCache();
        $schedule = (new Schedule())
            ->stateful($cache)
            ->replaceOwnerAfter(2)
            ->task(RecurringTask::cron('0 0 1 1 *', static fn() => null));

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), new SystemClock());
        $written = 0;

        // Once to take the schedule on, and again when the loop woke up to say it is there.
        $cache->whenTouched(
            ScheduleOwnership::keyFor('default'),
            static function (string $operation) use (&$written, $scheduler): void {
                if ('set' === $operation && 2 === ++$written) {
                    $scheduler->stop();
                }
            },
        );

        $async = pcntl_async_signals(true);
        pcntl_signal(SIGALRM, $scheduler->stop(...));
        pcntl_alarm(4);

        try {
            $scheduler->run(30.0, false);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals($async);
        }

        $this->assertSame(2, $written, 'the next run is months away, and the window is two seconds');
    }

    /**
     * A process whose tasks were replaced under it plans nothing more: what it worked out came
     * from a schedule the records no longer belong to.
     */
    public function testAPlannerWhoseTasksWereReplacedPlansNothingMore(): void
    {
        $log = self::log();
        $cache = new InMemoryCache();
        $clock = new TestClock();

        $schedule = (new Schedule())
            ->stateful($cache)
            ->task(RecurringTask::cron('* * * * *', static function () use ($log): void {
                $log[] = 'task';
            }));

        $generator = new TaskGenerator($schedule, $clock);

        $this->drain($generator);
        $clock->advance('+1 minute');

        $this->assertNotSame([], $this->drain($generator), 'the schedule was taken on');
        $this->assertFalse($generator->isFenced());

        // What a replacement planning other tasks leaves behind.
        $this->plantOwner($cache, 'default', 'elsewhere/1', $this->at('+2 minutes'), 'rev-of-another-schedule');

        $clock->advance('+1 minute');

        $this->assertSame([], $this->drain($generator));
        $this->assertTrue($generator->isFenced());
        $this->assertNull($generator->getNextRunDate(), 'nothing is due to a planner that was replaced');
    }

    /**
     * Taking a schedule over says nothing about the runs the process before it had started.
     * Those are the checkpoint's to hand back, under the revision they were claimed with.
     */
    public function testAChangeOfOwnerLeavesTheRecordsOfTheRunsAlone(): void
    {
        $log = self::log();
        $cache = new InMemoryCache();
        $clock = new TestClock();

        $task = static function () use ($log): void {
            $log[] = 'task';
        };

        $schedule = (new Schedule())->stateful($cache)->task(RecurringTask::cron('* * * * *', $task));
        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick();

        $key = $this->taskKey($task);
        /** @var mixed $before */
        $before = $cache->get($key);

        $this->assertNotNull($before);

        $taken = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));
        $taken->acquire('rev-of-another-schedule', $this->at('+2 minutes'), $schedule->getReplaceOwnerAfter());

        $this->assertSame($before, $cache->get($key));
    }

    /**
     * A run waits for a process slot after it was claimed, and the schedule can change hands
     * while it waits. Asked again as the run is started rather than remembered, and a run of a
     * schedule that is no longer this process's is given back rather than started.
     */
    public function testARunIsNotStartedOnceTheScheduleIsNoLongerThisProcesssToPlan(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $task = RecurringTask::cron('* * * * *', static fn() => null);
        $generator = new TaskGenerator((new Schedule())->stateful($cache)->task($task), $clock);

        $this->drain($generator);
        $clock->advance('+1 minute');
        [$first] = $this->drain($generator);

        $this->assertTrue($generator->markStarted($first));

        $clock->advance('+1 minute');
        [$second] = $this->drain($generator);

        // Taken over while the run it handed out was waiting for a process slot.
        $this->plantOwner($cache, 'default', 'elsewhere/1', $this->at('+2 minutes'), 'rev-of-another-schedule');

        $this->assertFalse($generator->markStarted($second));
        $this->assertTrue($generator->isFenced());
        $this->assertArrayHasKey(
            $second->triggeredAt->format('U.u'),
            array_filter(
                $this->recordOf($cache, $task->getId())[4],
                static fn(array $claim): bool => '' === $claim[0],
            ),
            'the run is given back',
        );
    }

    /**
     * Who is planning is asked and the start of a run is written in one hold of the schedule
     * lock. In two, a process could take the schedule over after the answer and before the
     * start, and the run would be started by a process that is no longer planning.
     */
    public function testWhoIsPlanningIsAskedInTheHoldOfTheLockARunIsStartedIn(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $lock = new CountingLock();
        $task = RecurringTask::cron('* * * * *', static fn() => null);
        $generator = new TaskGenerator((new Schedule())->stateful($cache)->lock($lock)->task($task), $clock);

        $this->drain($generator);
        $clock->advance('+1 minute');
        [$context] = $this->drain($generator);

        $holds = $this->holdsTouching($cache, $lock, $task);

        $this->assertTrue($generator->markStarted($context));
        $this->assertSame(['owner' => [$lock->acquisitions()], 'task' => [$lock->acquisitions()]], $holds->getArrayCopy());
    }

    /**
     * The same for the runs a tick hands out: each is claimed in the hold of the lock the
     * schedule was found to be this process's in.
     */
    public function testWhoIsPlanningIsAskedInTheHoldOfTheLockRunsAreClaimedIn(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $lock = new CountingLock();
        $task = RecurringTask::cron('* * * * *', static fn() => null);
        $generator = new TaskGenerator((new Schedule())->stateful($cache)->lock($lock)->task($task), $clock);

        $this->drain($generator);
        $clock->advance('+1 minute');

        $holds = $this->holdsTouching($cache, $lock, $task);

        $this->assertCount(1, $this->drain($generator));
        $this->assertSame(['owner' => [$lock->acquisitions()], 'task' => [$lock->acquisitions()]], $holds->getArrayCopy());
    }

    /**
     * A schedule with a state and no lock of its own is given one, so that two processes
     * starting at the same moment cannot both find the schedule free. Without it the read and
     * the write of the owner record are two steps with nothing between the two processes.
     */
    public function testTheOwnerRecordOfAScheduleWithNoLockOfItsOwnIsOnlyTouchedUnderALock(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $key = ScheduleOwnership::keyFor('default');
        /** @var ArrayObject<int, string> $unlocked */
        $unlocked = new ArrayObject();
        $touched = 0;

        $cache->whenTouched($key, static function (string $operation) use ($key, $unlocked, &$touched): void {
            ++$touched;
            $probe = FileLock::inTemporaryDirectory($key);

            if ($probe->acquire()) {
                $probe->release();
                $unlocked[] = $operation;
            }
        });

        $scheduler = $this->scheduler($cache, $clock, self::log());
        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->nextRunDate();
        $scheduler->tick();

        $this->assertGreaterThan(0, $touched);
        $this->assertSame([], $unlocked->getArrayCopy());
    }

    /**
     * Startup that failed past the point the schedule was taken on still hands it back, so the
     * next process is not left waiting out the window for one that is no longer running.
     */
    public function testATickThatFailedStillHandsTheScheduleBack(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();

        $schedule = (new Schedule())
            ->stateful($cache)
            ->task(RecurringTask::cron('* * * * *', static function (): void {
                throw new RuntimeException('Task failed.');
            }));

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);
        $scheduler->tick();
        $clock->advance('+1 minute');

        try {
            $scheduler->tick();
            $this->fail('the failing task was expected to end the tick');
        } catch (Throwable $error) {
            $this->assertStringContainsString('Task failed.', $error->getMessage());
        }

        $this->assertNull($cache->get(ScheduleOwnership::keyFor('default')));
        $this->assertSame(
            OwnershipStatus::Held,
            (new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex())))
                ->acquire('rev-1', $clock->now(), $schedule->getReplaceOwnerAfter()),
        );
    }

    /**
     * A run claimed by a process that never resolved it keeps what it was claimed under. The
     * process that takes the schedule over writes nothing of its own over that: the claim, its
     * owner and the moment it was made are the checkpoint's to hand back under the reclaim
     * window, and they say what the run was admitted under rather than what is configured now.
     */
    public function testARunLeftClaimedKeepsItsOwnerThroughAChangeOfOwner(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();

        $recurring = RecurringTask::cron('* * * * *', static fn() => null);
        $schedule = (new Schedule())->stateful($cache)->task($recurring);

        // Handed out and never resolved, the way a process killed mid-run leaves it.
        $generator = new TaskGenerator($schedule, $clock);
        $this->drain($generator);
        $clock->advance('+1 minute');
        $this->drain($generator);

        $claimed = $this->recordOf($cache, $recurring->getId());

        $this->assertSame(TaskStatus::Claimed, $claimed[1]);
        $this->assertSame(ProcessOwner::current(), $claimed[2]);

        $taken = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));
        $taken->acquire('rev-of-another-schedule', $this->at('+2 minutes'), $schedule->getReplaceOwnerAfter());

        $this->assertEquals($claimed, $this->recordOf($cache, $recurring->getId()));
    }

    /**
     * Taking the schedule over is not what hands the runs of the process before it back, and a
     * replacement does not wait for the processes holding them either: a claim is reclaimable
     * once its owner is proved gone or its reclaim window has run out, and the replacement
     * offers it again on the first tick it plans.
     */
    public function testAReplacementOffersAgainTheRunsTheProcessBeforeItLeftClaimed(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $work = static fn() => null;
        $task = RecurringTask::cron('* * * * *', $work);

        $before = (new Schedule())->stateful($cache)->reclaimAfter(60)->task($task);
        $generator = new TaskGenerator($before, $clock);

        $this->drain($generator);
        $clock->advance('+1 minute');
        $claimed = $this->drain($generator);

        $this->assertCount(1, $claimed);

        // Never resolved: the process holding the run went away with it in hand.
        $clock->advance('+2 minutes');

        $replacement = new TaskGenerator(
            (new Schedule())->stateful($cache)->reclaimAfter(60)->task(RecurringTask::cron('* * * * *', $work)),
            $clock,
        );
        $offered = $replacement->getTasks();
        $dates = [];

        foreach ($offered as $context => $_) {
            $dates[] = $context->triggeredAt->format('H:i:s');
        }

        $this->assertContains(
            $claimed[0]->triggeredAt->format('H:i:s'),
            $dates,
            'the run left claimed is offered again',
        );
    }

    /**
     * The replacement does not read what the process before it left as its own.
     *
     * What a run was admitted under is its task, and a task that was redefined is a task of
     * another identifier: the record of the one it replaced is left where it is rather than
     * read as the new one's and carried on under the configuration of the moment.
     */
    public function testARedefinedTaskDoesNotReadTheRecordOfTheOneItReplaced(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $work = static fn() => null;

        $before = RecurringTask::cron('* * * * *', $work);
        $generator = new TaskGenerator((new Schedule())->stateful($cache)->task($before), $clock);

        $this->drain($generator);
        $clock->advance('+1 minute');
        $this->drain($generator);

        $claimed = $this->recordOf($cache, $before->getId());

        $this->assertSame(TaskStatus::Claimed, $claimed[1]);

        // The same work on another trigger, which is another task as far as the records go.
        $after = RecurringTask::cron('*/5 * * * *', $work);

        $this->assertNotSame($before->getId(), $after->getId());

        $replacement = new TaskGenerator((new Schedule())->stateful($cache)->task($after), $clock);

        $clock->advance('+5 minutes');
        $this->drain($replacement);

        $this->assertEquals($claimed, $this->recordOf($cache, $before->getId()), 'left where it was');
        $this->assertNotSame(
            $claimed[0],
            $this->recordOf($cache, $after->getId())[0],
            'the replacement did not carry on from it',
        );
    }

    /**
     * Two spellings of one name are one schedule to the owner record, and the checkpoint is
     * found the same way: a replacement configured with another spelling carries on from the
     * position and the records of the process before it rather than from nothing.
     */
    public function testAReplacementSpellingTheNameAnotherWayReadsTheSameCheckpoint(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $task = RecurringTask::cron('* * * * *', static fn() => null);

        $before = new Scheduler(
            [(new Schedule('Reports'))->stateful($cache)->task($task)],
            new CallableTaskHandler(),
            $clock,
        );
        $before->tick();
        $clock->advance('+1 minute');

        $replacement = new Scheduler(
            [(new Schedule(' reports '))->stateful($cache)->task($task)],
            new CallableTaskHandler(),
            $clock,
        );

        $this->assertSame(1, $replacement->tick(), 'the run due since the tick of the process before it');
        $this->assertSame(0, $before->tick(), 'and recorded where that process reads it');
    }

    /**
     * A checkpoint written before the name was read this way sits under the name as it was
     * spelled. The process spelling it the same way finds it there, and writes what follows
     * where every spelling reads it.
     */
    public function testACheckpointWrittenUnderTheNameAsItWasSpelledIsStillRead(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $task = RecurringTask::cron('* * * * *', static fn() => null);
        $ran = $clock->now()->modify('-1 minute');

        $cache->set('yii_schedule_checkpoint_Reports', ['time' => $ran->format('U.u')]);
        $cache->set(
            'yii_schedule_checkpoint_' . hash('xxh3', 'Reports') . '_' . hash('xxh3', $task->getId()),
            ['time' => $ran->format('U.u'), 'status' => TaskStatus::Done->value, 'owner' => null, 'at' => null],
        );

        $checkpoint = new Checkpoint('Reports', $cache);
        $checkpoint->acquire([$task->getId()]);

        $this->assertEquals($ran, $checkpoint->time());
        $this->assertEquals($ran, $checkpoint->record($task->getId())[0] ?? null);

        $checkpoint->write($task->getId(), $clock->now(), TaskStatus::Done);
        $checkpoint->markTick($clock->now());
        $checkpoint->release();

        $respelled = new Checkpoint('reports', $cache);
        $respelled->acquire([$task->getId()]);

        $this->assertEquals($clock->now(), $respelled->time());
        $this->assertEquals($clock->now(), $respelled->record($task->getId())[0] ?? null);

        // What is written since is what is read, by the process that still spells it as before too.
        $checkpoint->acquire([$task->getId()]);

        $this->assertEquals($clock->now(), $checkpoint->time());
        $this->assertEquals($clock->now(), $checkpoint->record($task->getId())[0] ?? null);
    }

    public function testTwoSpellingsOfOneNameAreNotTwoSchedulesOfOneScheduler(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A schedule named "reports " is already registered in the scheduler as "Reports".');

        new Scheduler([new Schedule('Reports'), new Schedule('reports ')], new CallableTaskHandler(), new TestClock());
    }

    /**
     * A task named with withId() keeps its identifier through a change of what it runs or
     * when, so the identifiers alone would read two different schedules as one.
     *
     *
     * @param callable(Schedule): Schedule $before
     * @param callable(Schedule): Schedule $after
     */
    #[DataProvider('schedulesThatDifferBehindTheSameIdentifiers')]
    public function testAPlannerIsFencedByAChangeTheIdentifiersDoNotShow(callable $before, callable $after): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();

        $planner = new TaskGenerator($before((new Schedule())->stateful($cache)), $clock);
        $this->drain($planner);

        // The planner that replaces it in a process that outlived the first.
        $replacement = new TaskGenerator($after((new Schedule())->stateful($cache)), $clock);
        $this->drain($replacement);

        $clock->advance('+1 minute');

        $this->assertSame([], $this->drain($planner));
        $this->assertTrue($planner->isFenced());
        $this->assertFalse($replacement->isFenced());
    }

    /**
     * @return iterable<string, array{callable(Schedule): Schedule, callable(Schedule): Schedule}>
     */
    public static function schedulesThatDifferBehindTheSameIdentifiers(): iterable
    {
        $work = static fn() => null;

        yield 'another trigger' => [
            static fn(Schedule $schedule) => $schedule->task(RecurringTask::cron('* * * * *', $work)->withId('report')),
            static fn(Schedule $schedule) => $schedule->task(RecurringTask::cron('*/5 * * * *', $work)->withId('report')),
        ];

        yield 'another executable' => [
            static fn(Schedule $schedule) => $schedule->task(RecurringTask::cron('* * * * *', 'report:daily')->withId('report')),
            static fn(Schedule $schedule) => $schedule->task(RecurringTask::cron('* * * * *', 'report:weekly')->withId('report')),
        ];

        yield 'another policy for missed runs' => [
            static fn(Schedule $schedule) => $schedule->task(RecurringTask::cron('* * * * *', $work)),
            static fn(Schedule $schedule) => $schedule->task(RecurringTask::cron('* * * * *', $work))->processOnlyLastMissedRun(),
        ];

        yield 'another reclaim window' => [
            static fn(Schedule $schedule) => $schedule->task(RecurringTask::cron('* * * * *', $work)),
            static fn(Schedule $schedule) => $schedule->task(RecurringTask::cron('* * * * *', $work))->reclaimAfter(60),
        ];

        yield 'another revision of the application' => [
            static fn(Schedule $schedule) => $schedule->task(RecurringTask::cron('* * * * *', $work))->revision('v1'),
            static fn(Schedule $schedule) => $schedule->task(RecurringTask::cron('* * * * *', $work))->revision('v2'),
        ];
    }

    /**
     * A revision the application gave is the whole of what the schedule is taken on with: the
     * application has said that what it runs is the same.
     */
    public function testARevisionOfTheApplicationStandsForItsTasks(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $work = static fn() => null;

        $planner = new TaskGenerator(
            (new Schedule())->stateful($cache)->revision('v1')->task(RecurringTask::cron('* * * * *', $work)),
            $clock,
        );
        $this->drain($planner);

        $other = new TaskGenerator(
            (new Schedule())->stateful($cache)->revision('v1')->task(RecurringTask::cron('*/5 * * * *', $work)),
            $clock,
        );
        $this->drain($other);

        $clock->advance('+1 minute');
        $this->drain($planner);

        $this->assertFalse($planner->isFenced());
    }

    public function testAScheduleHasNoRevisionUntilItIsGivenOne(): void
    {
        $schedule = new Schedule();

        $this->assertNull($schedule->getRevision());
        $this->assertSame('2026-12-08.1', $schedule->revision('2026-12-08.1')->getRevision());
    }

    public function testAnEmptyRevisionIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The schedule revision must not be empty.');

        (new Schedule())->revision('');
    }

    /**
     * What a run was admitted under is written into its claim once, and nothing recorded about
     * the run afterwards writes anything else there: not its start, not the child it is handed
     * to, not a change of owner, and not the process that takes the run back.
     */
    public function testAClaimKeepsTheRevisionItsRunWasAdmittedUnder(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $task = RecurringTask::cron('* * * * *', static fn() => null)->withId('report');
        $schedule = static fn(): Schedule => (new Schedule())
            ->stateful($cache)
            ->revision('v1')
            ->reclaimAfter(60)
            ->task($task);
        $admittedUnder = ScheduleOwnership::revisionOf(['revision', 'v1']);

        $generator = new TaskGenerator($schedule(), $clock);
        $this->drain($generator);
        $clock->advance('+1 minute');
        [$context] = $this->drain($generator);
        $run = $context->triggeredAt->format('U.u');

        $this->assertSame($admittedUnder, $this->admittedUnder($cache, 'report', $run));

        $generator->markStarted($context);
        $generator->assignChildOwner($context, 1);

        $this->assertSame($admittedUnder, $this->admittedUnder($cache, 'report', $run));

        // Past the reclaim window, the run is taken back by the process that took the schedule over.
        $clock->advance('+90 seconds');
        $replacement = new TaskGenerator($schedule(), $clock);

        $this->assertContains($run, array_map(
            static fn(TaskContext $offered): string => $offered->triggeredAt->format('U.u'),
            $this->drain($replacement),
        ));
        $this->assertSame($admittedUnder, $this->admittedUnder($cache, 'report', $run));
    }

    /**
     * A task named with withId() keeps its identifier, and with it its record, through a change
     * of what it runs. The run its record holds was admitted under what it ran then, and a
     * process that has something else under that identifier does not run it: the claim is left
     * as it was found, and the task carries on from the runs after it.
     */
    public function testARunAdmittedUnderAnotherRevisionIsLeftAsItWasFound(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $schedule = static fn(string $command): Schedule => (new Schedule())
            ->stateful($cache)
            ->reclaimAfter(60)
            ->task(RecurringTask::cron('* * * * *', $command)->withId('report'));

        $before = new TaskGenerator($schedule('report:daily'), $clock);
        $this->drain($before);
        $clock->advance('+1 minute');
        [$context] = $this->drain($before);
        $run = $context->triggeredAt->format('U.u');
        $claim = $this->recordOf($cache, 'report')[4][$run] ?? null;

        $this->assertNotNull($claim);

        // The reclaim window has run out, so a process of the same revision would take the run back.
        $clock->advance('+2 minutes');
        $replacement = new TaskGenerator($schedule('report:weekly'), $clock);
        $offered = array_map(
            static fn(TaskContext $offered): string => $offered->triggeredAt->format('U.u'),
            $this->drain($replacement),
        );

        $this->assertNotSame([], $offered, 'the runs since are the replacement\'s to plan');
        $this->assertNotContains($run, $offered);
        $this->assertEquals($claim, $this->recordOf($cache, 'report')[4][$run] ?? null);
        $this->assertGreaterThan($clock->now(), $replacement->getNextRunDate(), 'and it is nothing to wake up for');

        // The revision the run was admitted under is the one that takes it back.
        $restored = new TaskGenerator($schedule('report:daily'), $clock);

        $this->assertContains($run, array_map(
            static fn(TaskContext $offered): string => $offered->triggeredAt->format('U.u'),
            $this->drain($restored),
        ));
    }

    /**
     * A claim written before claims carried a revision says nothing about what it was admitted
     * under, and is taken back by whichever revision finds it rather than never.
     */
    public function testAClaimWithNoRevisionIsTakenBackUnderAnyRevision(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $task = RecurringTask::cron('* * * * *', 'report:daily')->withId('report');
        $claimed = $clock->now();

        $cache->set('yii_schedule_checkpoint_default', ['time' => $claimed->format('U.u')]);
        $cache->set(
            'yii_schedule_checkpoint_' . hash('xxh3', 'default') . '_' . hash('xxh3', 'report'),
            ['time' => $claimed->format('U.u'), 'status' => 'claimed', 'owner' => 'elsewhere/1', 'at' => $claimed->format('U.u')],
        );

        $clock->advance('+90 seconds');
        $generator = new TaskGenerator((new Schedule())->stateful($cache)->reclaimAfter(60)->task($task), $clock);

        $this->assertContains($claimed->format('U.u'), array_map(
            static fn(TaskContext $offered): string => $offered->triggeredAt->format('U.u'),
            $this->drain($generator),
        ));
    }

    /**
     * The process that takes a schedule over sorts the runs the one before it left claimed by
     * what it can find out about the process holding each, and waits for none of them: a run
     * of a process that is gone is made at once, a day short of its reclaim window, and the
     * others are left where they are and said to be.
     */
    public function testTakingAScheduleOverSortsTheRunsLeftClaimedWithoutWaitingForAnyOfThem(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $log = self::log();
        $logger = new RecordingLogger();
        $gone = ProcessOwner::host() . '/' . $this->reapedPid();
        $live = $this->sleepingPid();
        $claimed = $clock->now();
        $schedule = (new Schedule())->stateful($cache);

        try {
            $owners = [
                'gone' => [$gone, null],
                'live' => [ProcessOwner::host() . '/' . $live, null],
                'unknown' => ['elsewhere/1', null],
                'changed' => [$gone, 'another-revision'],
            ];

            $cache->set('yii_schedule_checkpoint_default', ['time' => $claimed->format('U.u')]);

            foreach ($owners as $id => [$owner, $revision]) {
                $schedule->task(RecurringTask::cron('* * * * *', static function () use ($log, $id): void {
                    $log[] = $id;
                })->withId($id));

                $cache->set(
                    'yii_schedule_checkpoint_' . hash('xxh3', 'default') . '_' . hash('xxh3', $id),
                    ['time' => $claimed->format('U.u'), 'status' => 'claimed', 'owner' => $owner, 'at' => $claimed->format('U.u')]
                    + (null === $revision ? [] : ['revision' => $revision]),
                );
            }

            // The planner that claimed them was killed, and its record is all it left.
            $this->plantOwner($cache, 'default', $gone, $claimed);
            $clock->advance('+30 seconds');

            $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, null, $logger);

            $this->assertSame(1, $scheduler->tick());
            $this->assertSame(['gone'], $log->getArrayCopy());

            foreach (['live', 'unknown', 'changed'] as $id) {
                $this->assertSame(
                    [TaskStatus::Claimed, $owners[$id][0]],
                    array_slice($this->recordOf($cache, $id), 1, 2),
                    sprintf('the run of "%s" is left to whoever holds it', $id),
                );
            }

            $said = array_values(array_filter(
                $logger->records,
                static fn(array $record): bool => str_contains($record['message'], 'was taken on with claimed runs'),
            ));

            $this->assertCount(1, $said);
            $this->assertSame(LogLevel::WARNING, $said[0]['level']);
            $this->assertSame(
                ['schedule' => 'default', 'reclaimable' => 1, 'live' => 1, 'unknown' => 1, 'otherRevision' => 1],
                $said[0]['context'],
            );
        } finally {
            posix_kill($live, SIGKILL);
            pcntl_waitpid($live, $status);
        }
    }

    public function testAScheduleTakenOnWithNothingLeftClaimedSaysNothing(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $logger = new RecordingLogger();

        $schedule = (new Schedule())->stateful($cache)->task(RecurringTask::cron('* * * * *', static fn() => null));
        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, null, $logger);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick();

        $this->assertSame([], $logger->records);
    }

    /**
     * Which hold of the lock each read or write of the owner record and each write of the
     * record of a task is made in, from here on. A hold is numbered by how many times the lock
     * had been taken by then, and a touch outside any hold is numbered zero.
     *
     * @return ArrayObject<string, list<int>>
     */
    private function holdsTouching(InMemoryCache $cache, CountingLock $lock, RecurringTask $task): ArrayObject
    {
        /** @var ArrayObject<string, list<int>> $holds */
        $holds = new ArrayObject();

        $note = static function (string $what) use ($holds, $lock): void {
            $hold = $lock->isHeld() ? $lock->acquisitions() : 0;
            $seen = $holds[$what] ?? [];

            if (!in_array($hold, $seen, true)) {
                $seen[] = $hold;
            }

            $holds[$what] = $seen;
        };

        $cache->whenTouched(ScheduleOwnership::keyFor('default'), static fn() => $note('owner'));
        $cache->whenTouched(
            'yii_schedule_checkpoint_' . hash('xxh3', 'default') . '_' . hash('xxh3', $task->getId()),
            static function (string $operation) use ($note): void {
                if ('set' === $operation) {
                    $note('task');
                }
            },
        );

        return $holds;
    }

    /**
     * A pid of this host that is certainly not a process any more.
     */
    private function reapedPid(): int
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('Asking about a process needs ext-pcntl and ext-posix.');
        }

        $pid = pcntl_fork();

        if (0 === $pid) {
            posix_kill((int) getmypid(), SIGKILL);
        }

        if (-1 === $pid) {
            $this->markTestSkipped('This build of PHP cannot fork.');
        }

        pcntl_waitpid($pid, $status);

        return $pid;
    }

    /**
     * A pid of this host that is a process for as long as the test leaves it one.
     */
    private function sleepingPid(): int
    {
        $pid = pcntl_fork();

        if (0 === $pid) {
            sleep(60);
            posix_kill((int) getmypid(), SIGKILL);
        }

        if (-1 === $pid) {
            $this->markTestSkipped('This build of PHP cannot fork.');
        }

        return $pid;
    }

    /** What the claim of one run of a task says the run was admitted under. */
    private function admittedUnder(InMemoryCache $cache, string $taskId, string $run): ?string
    {
        return ($this->recordOf($cache, $taskId)[4][$run] ?? null)[2] ?? null;
    }

    /**
     * The record of one task, as the checkpoint reads it back.
     *
     * @return array{DateTimeImmutable, TaskStatus, string|null, DateTimeImmutable|null, array<string, array{string, DateTimeImmutable, string|null}>}
     */
    private function recordOf(InMemoryCache $cache, string $taskId): array
    {
        $checkpoint = new Checkpoint('default', $cache);
        $checkpoint->acquire([$taskId]);
        $record = $checkpoint->record($taskId);
        $checkpoint->release();

        $this->assertNotNull($record);

        return $record;
    }

    /**
     * @param ArrayObject<int, string> $log
     */
    private function scheduler(InMemoryCache $cache, TestClock $clock, ArrayObject $log): Scheduler
    {
        $schedule = (new Schedule())
            ->stateful($cache)
            ->task(RecurringTask::cron('* * * * *', static function () use ($log): void {
                $log[] = 'task';
            }));

        return new Scheduler([$schedule], new CallableTaskHandler(), $clock);
    }

    /**
     * The runs a generator hands out, which claims every one of them.
     *
     * @return list<TaskContext>
     */
    private function drain(TaskGenerator $generator): array
    {
        $due = [];

        foreach ($generator->getTasks() as $context => $_) {
            $due[] = $context;
        }

        return $due;
    }

    /**
     * A record of what the tasks of a test did, in the order they did it.
     *
     * @return ArrayObject<int, string>
     */
    private static function log(): ArrayObject
    {
        return new ArrayObject();
    }

    private function plantOwner(
        InMemoryCache $cache,
        string $schedule,
        string $owner,
        DateTimeImmutable $seen,
        string $revision = 'rev-1',
    ): void {
        $cache->set(ScheduleOwnership::keyFor($schedule), [
            'owner' => $owner,
            'revision' => $revision,
            'since' => $seen->format('U.u'),
            'seen' => $seen->format('U.u'),
        ]);
    }

    /** The key the record of one task is kept under, built the way the checkpoint builds it. */
    private function taskKey(callable $task, string $scheduleName = 'default'): string
    {
        return 'yii_schedule_checkpoint_'
            . hash('xxh3', $scheduleName)
            . '_'
            . hash('xxh3', RecurringTask::cron('* * * * *', $task)->getId());
    }

    private function at(string $modifier = 'now'): DateTimeImmutable
    {
        $base = new DateTimeImmutable('2026-01-01 00:00:00+00:00');

        return 'now' === $modifier ? $base : $base->modify($modifier);
    }
}
