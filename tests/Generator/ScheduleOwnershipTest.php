<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Generator;

use DateInterval;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\Generator\OwnershipStatus;
use Yiisoft\Scheduler\Generator\ProcessOwner;
use Yiisoft\Scheduler\Generator\ScheduleOwnership;
use Yiisoft\Scheduler\Lock\MutexLock;
use Yiisoft\Scheduler\Tests\Support\CountingLock;
use Yiisoft\Scheduler\Tests\Support\InMemoryCache;
use Yiisoft\Scheduler\Tests\Support\InMemoryMutex;

use function function_exists;
use function is_array;
use function is_string;
use function sleep;
use function sprintf;

use const SIGKILL;

/**
 * Which process plans a schedule.
 *
 * One at a time, found by the name of the schedule however it was spelled, and replaced only
 * once the process holding it is gone or has not been heard from for long enough.
 */
final class ScheduleOwnershipTest extends TestCase
{
    public function testAFreeScheduleIsTakenOn(): void
    {
        $cache = new InMemoryCache();
        $ownership = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));

        $this->assertSame(OwnershipStatus::Held, $ownership->acquire('rev-1', $this->at(), $this->window()));
        $this->assertSame(ProcessOwner::current(), $ownership->holder());
    }

    public function testASecondProcessPlansNothingWhileTheFirstHoldsTheSchedule(): void
    {
        $cache = new InMemoryCache();
        $this->plantOwner($cache, 'default', 'elsewhere/1', 'rev-1', $this->at());

        $ownership = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));

        $this->assertSame(OwnershipStatus::Taken, $ownership->acquire('rev-1', $this->at(), $this->window()));
        $this->assertSame('elsewhere/1', $ownership->holder());
    }

    public function testTwoSchedulesOfTheirOwnAreOwnedApart(): void
    {
        $cache = new InMemoryCache();
        $this->plantOwner($cache, 'reports', 'elsewhere/1', 'rev-1', $this->at());

        $ownership = new ScheduleOwnership('invoices', $cache, new MutexLock(new InMemoryMutex()));

        $this->assertSame(OwnershipStatus::Held, $ownership->acquire('rev-1', $this->at(), $this->window()));
    }

    /**
     * The differences a name picks up between two configuration files are not two schedules,
     * and reading them as two would put two processes on one set of records.
     */
    public function testOneNameSpelledTwoWaysIsOneSchedule(): void
    {
        $cache = new InMemoryCache();
        $this->plantOwner($cache, 'default', 'elsewhere/1', 'rev-1', $this->at());

        foreach ([' default ', 'Default', "default\n"] as $spelling) {
            $this->assertSame(
                OwnershipStatus::Taken,
                (new ScheduleOwnership($spelling, $cache, new MutexLock(new InMemoryMutex())))->acquire('rev-1', $this->at(), $this->window()),
                sprintf('"%s" is the schedule named "default"', $spelling),
            );
        }
    }

    public function testTwoNamesThatDifferByMoreThanSpacingAreTwoSchedules(): void
    {
        $cache = new InMemoryCache();
        $this->plantOwner($cache, 'default', 'elsewhere/1', 'rev-1', $this->at());

        $ownership = new ScheduleOwnership('default reports', $cache, new MutexLock(new InMemoryMutex()));

        $this->assertSame(OwnershipStatus::Held, $ownership->acquire('rev-1', $this->at(), $this->window()));
    }

    public function testAScheduleHandedBackIsFreeForTheNextProcess(): void
    {
        $cache = new InMemoryCache();
        $ownership = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));

        $ownership->acquire('rev-1', $this->at(), $this->window());
        $ownership->release();

        $this->assertNull($ownership->holder());
        $this->assertSame(
            OwnershipStatus::Held,
            (new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex())))->acquire('rev-1', $this->at(), $this->window()),
        );
    }

    /**
     * A planner that was killed says nothing on the way out. The next process takes the
     * schedule over once the window since that one was last heard from has run out.
     */
    public function testACrashedOwnerIsReplacedOnceTheWindowHasRunOut(): void
    {
        $cache = new InMemoryCache();
        $this->plantOwner($cache, 'default', 'elsewhere/1', 'rev-1', $this->at());

        $ownership = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));
        $window = new DateInterval('PT1M');

        $this->assertSame(OwnershipStatus::Taken, $ownership->acquire('rev-1', $this->at('+59 seconds'), $window));
        $this->assertSame(OwnershipStatus::Held, $ownership->acquire('rev-1', $this->at('+1 minute'), $window));
        $this->assertSame(ProcessOwner::current(), $ownership->holder());
    }

    /**
     * A process of this host can be asked about rather than waited out, which is the common
     * case: a `schedule:run` killed mid-tick is replaced by the next one a minute later.
     */
    public function testAnOwnerProvedGoneIsReplacedAtOnce(): void
    {
        $cache = new InMemoryCache();
        $gone = $this->reapedPid();
        $this->plantOwner($cache, 'default', ProcessOwner::host() . '/' . $gone, 'rev-1', $this->at());

        $ownership = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));

        $this->assertSame(OwnershipStatus::Held, $ownership->acquire('rev-1', $this->at(), $this->window()));
    }

    /**
     * A planner with nothing due sleeps until the next run and writes nothing while it does.
     * The window bounds the wait for an owner that cannot be asked about, and this one can.
     */
    public function testAnOwnerKnownToBeThereIsKeptHoweverLongAgoItWasHeardFrom(): void
    {
        $cache = new InMemoryCache();
        $live = $this->sleepingPid();

        try {
            $this->plantOwner($cache, 'default', ProcessOwner::host() . '/' . $live, 'rev-1', $this->at());

            $ownership = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));
            $window = new DateInterval('PT1M');

            $this->assertSame(OwnershipStatus::Taken, $ownership->acquire('rev-1', $this->at('+1 hour'), $window));
            $this->assertSame(ProcessOwner::host() . '/' . $live, $ownership->holder());
        } finally {
            posix_kill($live, SIGKILL);
            pcntl_waitpid($live, $status);
        }

        // The same record, once the process it names is gone.
        $this->assertSame(OwnershipStatus::Held, $ownership->acquire('rev-1', $this->at('+1 hour'), $window));
    }

    public function testTheOwnerSaysWhenItHasToBeHeardFromAgain(): void
    {
        $cache = new InMemoryCache();
        $ownership = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));
        $window = new DateInterval('PT1M');

        $this->assertNull($ownership->renewAt($window));

        $ownership->acquire('rev-1', $this->at(), $window);

        $this->assertEquals($this->at('+30 seconds'), $ownership->renewAt($window));

        $ownership->keep('rev-1', $this->at('+40 seconds'), $window);

        $this->assertEquals($this->at('+70 seconds'), $ownership->renewAt($window));

        $ownership->release();

        $this->assertNull($ownership->renewAt($window));
    }

    public function testAPlannerThatNeverStartedLeavesNothingBehind(): void
    {
        $cache = new InMemoryCache();
        $this->plantOwner($cache, 'default', 'elsewhere/1', 'rev-1', $this->at());

        $ownership = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));

        $this->assertSame(OwnershipStatus::Taken, $ownership->acquire('rev-1', $this->at(), $this->window()));

        // Releasing what was never acquired leaves the process that does hold it alone.
        $ownership->release();

        $this->assertSame('elsewhere/1', $ownership->holder());
    }

    public function testTasksChangingUnderAnOwnerFenceIt(): void
    {
        $cache = new InMemoryCache();
        $ownership = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));

        $ownership->acquire('rev-1', $this->at(), $this->window());

        $this->assertSame(OwnershipStatus::Fenced, $ownership->keep('rev-2', $this->at('+1 minute'), $this->window()));
    }

    public function testAReplacementPlanningOtherTasksFencesTheOneBeforeIt(): void
    {
        $cache = new InMemoryCache();
        $ownership = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));

        $ownership->acquire('rev-1', $this->at(), $this->window());

        // What a replacement writes once it has taken the schedule over.
        $this->plantOwner($cache, 'default', 'elsewhere/1', 'rev-2', $this->at('+1 minute'));

        $this->assertSame(OwnershipStatus::Fenced, $ownership->keep('rev-1', $this->at('+2 minutes'), $this->window()));
    }

    public function testAnOwnerFencedOnceStaysFenced(): void
    {
        $cache = new InMemoryCache();
        $ownership = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));

        $ownership->acquire('rev-1', $this->at(), $this->window());
        $ownership->keep('rev-2', $this->at('+1 minute'), $this->window());

        // Nothing was written under the tasks it was fenced over.
        $this->assertSame('rev-1', $this->plantedRevision($cache, 'default'));
    }

    /**
     * A process fenced by its own tasks changing still wrote the record the state holds, and
     * it is that process's to take away when it stops.
     */
    public function testAnOwnerFencedByItsOwnTasksStillHandsTheScheduleBack(): void
    {
        $cache = new InMemoryCache();
        $ownership = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));

        $ownership->acquire('rev-1', $this->at(), $this->window());
        $ownership->keep('rev-2', $this->at('+1 minute'), $this->window());
        $ownership->release();

        $this->assertNull($ownership->holder());
    }

    public function testAFencedOwnerLeavesTheRecordOfItsReplacementAlone(): void
    {
        $cache = new InMemoryCache();
        $ownership = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));

        $ownership->acquire('rev-1', $this->at(), $this->window());
        $ownership->keep('rev-2', $this->at('+1 minute'), $this->window());

        // Another planner of this process took the schedule over with the tasks as they are now.
        $replacement = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));
        $replacement->acquire('rev-2', $this->at('+1 minute'), $this->window());

        $ownership->release();

        $this->assertSame(ProcessOwner::current(), $ownership->holder());
        $this->assertSame('rev-2', $this->plantedRevision($cache, 'default'));
    }

    public function testAnOwnerTakenOverByAProcessPlanningTheSameTasksPlansNothing(): void
    {
        $cache = new InMemoryCache();
        $ownership = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));

        $ownership->acquire('rev-1', $this->at(), $this->window());
        $this->plantOwner($cache, 'default', 'elsewhere/1', 'rev-1', $this->at('+1 minute'));

        $this->assertSame(OwnershipStatus::Taken, $ownership->keep('rev-1', $this->at('+2 minutes'), $this->window()));
    }

    public function testTheOwnerIsSaidToBeThereAgainOnlyOnceTheWindowIsHalfSpent(): void
    {
        $cache = new InMemoryCache();
        $ownership = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));
        $window = new DateInterval('PT1M');

        $ownership->acquire('rev-1', $this->at(), $window);
        $writes = $cache->writes();

        $this->assertSame(OwnershipStatus::Held, $ownership->keep('rev-1', $this->at('+29 seconds'), $window));
        $this->assertSame(0, $cache->writes() - $writes, 'a tick is not news');

        $this->assertSame(OwnershipStatus::Held, $ownership->keep('rev-1', $this->at('+30 seconds'), $window));
        $this->assertSame(1, $cache->writes() - $writes, 'the record is older than half the window');
    }

    /**
     * Half a record names nobody. Read as an owner that can never be proved gone, it would
     * keep every process out of the schedule until the window ran out.
     */
    public function testAHalfWrittenRecordIsNoOwner(): void
    {
        $cache = new InMemoryCache();
        $cache->set(ScheduleOwnership::keyFor('default'), ['owner' => 'elsewhere/1']);

        $ownership = new ScheduleOwnership('default', $cache, new MutexLock(new InMemoryMutex()));

        $this->assertSame(OwnershipStatus::Held, $ownership->acquire('rev-1', $this->at(), $this->window()));
    }

    /**
     * Refused rather than run: without a lock two processes starting at the same moment both
     * read the schedule as free and both write themselves in.
     */
    public function testAStateIsNotTakenWithoutALock(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'Which process is planning schedule "default" cannot be kept in a state without a lock.',
        );

        new ScheduleOwnership('default', new InMemoryCache());
    }

    /**
     * A caller already holding the schedule lock asks without the lock being taken a second
     * time, which would wait on the caller itself.
     */
    public function testACallerHoldingTheLockAsksWithoutTakingItAgain(): void
    {
        $cache = new InMemoryCache();
        $lock = new CountingLock();
        $ownership = new ScheduleOwnership('default', $cache, $lock);

        $this->assertTrue($lock->acquire());

        $status = $ownership->whileLocked(
            fn(): OwnershipStatus => $ownership->acquire('rev-1', $this->at(), $this->window()),
        );

        $this->assertSame(OwnershipStatus::Held, $status);
        $this->assertSame(1, $lock->acquisitions());
        $this->assertTrue($lock->isHeld(), 'the lock is the caller\'s to release');

        $lock->release();
        $ownership->release();

        $this->assertSame(2, $lock->acquisitions(), 'taken again once the caller no longer holds it');
        $this->assertFalse($lock->isHeld());
    }

    public function testAScheduleWithNoStateIsAlwaysThisProcesssToPlan(): void
    {
        $ownership = new ScheduleOwnership('default');

        $this->assertSame(OwnershipStatus::Held, $ownership->acquire('rev-1', $this->at(), $this->window()));
        $this->assertSame(OwnershipStatus::Held, $ownership->keep('rev-1', $this->at(), $this->window()));
        $this->assertNull($ownership->holder());
    }

    public function testAScheduleWithNoStateStillFencesTasksThatChangedUnderIt(): void
    {
        $ownership = new ScheduleOwnership('default');

        $ownership->acquire('rev-1', $this->at(), $this->window());

        $this->assertSame(OwnershipStatus::Fenced, $ownership->keep('rev-2', $this->at(), $this->window()));
    }

    public function testTheTasksOfASchedulePlusOneReadDifferently(): void
    {
        $this->assertNotSame(
            ScheduleOwnership::revisionOf(['a', 'b']),
            ScheduleOwnership::revisionOf(['a', 'b', 'c']),
        );
        $this->assertSame(
            ScheduleOwnership::revisionOf(['a', 'b']),
            ScheduleOwnership::revisionOf(['a', 'b']),
        );
        $this->assertNotSame(
            ScheduleOwnership::revisionOf(['a', 'b']),
            ScheduleOwnership::revisionOf(['b', 'a']),
        );
    }

    /**
     * The record another process would have left, written straight into the state.
     */
    private function plantOwner(
        InMemoryCache $cache,
        string $schedule,
        string $owner,
        string $revision,
        DateTimeImmutable $seen,
    ): void {
        $cache->set(ScheduleOwnership::keyFor($schedule), [
            'owner' => $owner,
            'revision' => $revision,
            'since' => $seen->format('U.u'),
            'seen' => $seen->format('U.u'),
        ]);
    }

    private function plantedRevision(InMemoryCache $cache, string $schedule): ?string
    {
        /** @var mixed $record */
        $record = $cache->get(ScheduleOwnership::keyFor($schedule));

        if (!is_array($record) || !isset($record['revision']) || !is_string($record['revision'])) {
            return null;
        }

        return $record['revision'];
    }

    /**
     * A pid of this host that is certainly not a process any more.
     */
    private function reapedPid(): int
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('A pid known to be gone needs ext-pcntl.');
        }

        $pid = pcntl_fork();

        if (0 === $pid) {
            exit(0);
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
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('A pid known to be there needs ext-pcntl and ext-posix.');
        }

        $pid = pcntl_fork();

        if (0 === $pid) {
            sleep(60);
            exit(0);
        }

        if (-1 === $pid) {
            $this->markTestSkipped('This build of PHP cannot fork.');
        }

        return $pid;
    }

    private function at(string $modifier = 'now'): DateTimeImmutable
    {
        $base = new DateTimeImmutable('2026-01-01 00:00:00+00:00');

        return 'now' === $modifier ? $base : $base->modify($modifier);
    }

    private function window(): DateInterval
    {
        return new DateInterval('P1D');
    }
}
