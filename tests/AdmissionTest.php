<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use RuntimeException;
use Stringable;
use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\Handler\CallableTaskHandler;
use Yiisoft\Scheduler\Ledger\ExecutionAuthority;
use Yiisoft\Scheduler\Ledger\ExecutionIdentity;
use Yiisoft\Scheduler\Ledger\ExecutionOutcome;
use Yiisoft\Scheduler\Ledger\ExecutionPhase;
use Yiisoft\Scheduler\Ledger\InMemoryLedger;
use Yiisoft\Scheduler\Ledger\LaunchDescription;
use Yiisoft\Scheduler\Ledger\LaunchFact;
use Yiisoft\Scheduler\Overlap;
use Yiisoft\Scheduler\RecurringTask;
use Yiisoft\Scheduler\Schedule;
use Yiisoft\Scheduler\Scheduler;
use Yiisoft\Scheduler\Tests\Support\InMemoryCache;
use Yiisoft\Scheduler\Tests\Support\InterceptedLedger;
use Yiisoft\Scheduler\Tests\Support\StaleLedgerQueries;
use Yiisoft\Scheduler\Tests\Support\TestClock;
use Yiisoft\Scheduler\Tests\Support\WriteOnlyLedger;

use function count;
use function microtime;
use function pcntl_waitpid;
use function posix_kill;
use function sleep;
use function sprintf;
use function str_contains;
use function usleep;

use const SIGKILL;
use const WNOHANG;

/**
 * Whether an occurrence can be started now: the task's own answer about overlapping itself, and
 * the room its source has left. Both are read from the ledger, so an execution started by a
 * planner that is no longer here still counts.
 *
 * The executions held in these tests are written straight to the ledger, which is what another
 * planner on another host looks like from here.
 */
final class AdmissionTest extends TestCase
{
    public function testTheCapacityOfASourceIsAtLeastOneExecution(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('at least one execution, 0 given');

        (new Schedule())->capacity(0);
    }

    public function testALedgerThatCannotBeReadIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('has to be read as well as written');

        (new Schedule())->ledger(new WriteOnlyLedger());
    }

    #[RequiresPhpExtension('pcntl')]
    public function testATaskAlreadyRunningSomewhereElseIsNotStartedAgain(): void
    {
        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $cache = new InMemoryCache();
        $task = RecurringTask::cron('* * * * *', static fn() => null)->withId('report');

        $scheduler = $this->scheduler($cache, $ledger, $clock, [$task]);
        $scheduler->tick();
        $clock->advance('+1 minute');

        $due = $clock->now();
        $this->hold($ledger, 'report', $due->modify('-1 hour'));
        $scheduler->tick(true);

        $this->assertCount(1, $ledger->holdingProcess('default', 10), 'nothing was started beside the run held');

        // The occurrence was decided rather than left: the ledger says what became of it, and
        // the tick after this one has nothing of it to offer.
        $record = $ledger->find(new ExecutionIdentity('default', 'report', $due));

        $this->assertNotNull($record);
        $this->assertSame(ExecutionOutcome::Skipped, $record->outcome);
        $this->assertSame(ExecutionPhase::Terminal, $record->phase);

        $scheduler->tick(true);

        $this->assertCount(1, $ledger->holdingProcess('default', 10), 'the skipped run is not offered again');
        $this->reap($scheduler);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testATaskThatAllowsOverlapIsStartedAnyway(): void
    {
        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $cache = new InMemoryCache();
        $task = RecurringTask::cron('* * * * *', static fn() => null)->withId('report')
            ->withOverlap(Overlap::Allow);

        $scheduler = $this->scheduler($cache, $ledger, $clock, [$task]);
        $scheduler->tick();
        $clock->advance('+1 minute');

        $due = $clock->now();
        $this->hold($ledger, 'report', $due->modify('-1 hour'));
        $scheduler->tick(true);

        $this->assertCount(2, $ledger->holdingProcess('default', 10), 'the run held, and the one just started');

        // What the record says was launched, which outlives the process that was launched.
        $record = $ledger->find(new ExecutionIdentity('default', 'report', $due));

        $this->assertNotNull($record);
        $this->assertSame(LaunchFact::Started, $record->launch);
        $this->assertNotNull($record->process);
        $this->reap($scheduler);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testTwoTasksOfOneSourceAnswerForThemselves(): void
    {
        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $cache = new InMemoryCache();

        $together = RecurringTask::cron('* * * * *', static fn() => null)->withId('together')
            ->withOverlap(Overlap::Allow);
        $alone = RecurringTask::cron('* * * * *', static fn() => null)->withId('alone')
            ->withOverlap(Overlap::Skip);

        $scheduler = $this->scheduler($cache, $ledger, $clock, [$together, $alone]);
        $scheduler->tick();
        $clock->advance('+1 minute');

        $this->hold($ledger, 'together', $clock->now()->modify('-1 hour'));
        $this->hold($ledger, 'alone', $clock->now()->modify('-1 hour'));
        $scheduler->tick(true);

        $held = $ledger->holdingProcess('default', 10);
        $started = [];

        foreach ($held as $record) {
            $started[$record->identity->taskId] = ($started[$record->identity->taskId] ?? 0) + 1;
        }

        $this->assertSame(['together' => 2, 'alone' => 1], $started);
        $this->reap($scheduler);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testARunWithNoRoomIsLeftDueRatherThanRecorded(): void
    {
        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $cache = new InMemoryCache();
        $task = RecurringTask::cron('* * * * *', static fn() => null)->withId('report');

        $scheduler = $this->scheduler($cache, $ledger, $clock, [$task], capacity: 1);
        $scheduler->tick();
        $clock->advance('+1 minute');

        $occupant = $this->hold($ledger, 'other', $clock->now()->modify('-1 hour'));
        $scheduler->tick(true);

        $this->assertCount(1, $ledger->holdingProcess('default', 10), 'the source was full');

        // The occurrence was never acknowledged, so it is still the schedule's to offer. The
        // capacity comes back when the execution gives its process up, and not before.
        $ledger->releaseProcess(
            $occupant,
            ExecutionAuthority::forAttempt($occupant, 1),
            new LaunchDescription('elsewhere', 4242, attempt: 1),
            null,
            $clock->now(),
        );

        $scheduler->tick(true);

        $this->assertCount(1, $ledger->holdingProcess('default', 10), 'the run nobody made is made now');
        $this->assertSame('report', $ledger->holdingProcess('default', 10)[0]->identity->taskId);
        $this->reap($scheduler);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testAnExecutionHoldingAProcessOutlivesThePlannerThatStartedIt(): void
    {
        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $cache = new InMemoryCache();
        $task = RecurringTask::cron('* * * * *', static fn() => null)->withId('report');

        $this->scheduler($cache, $ledger, $clock, [$task], capacity: 1)->tick();
        $clock->advance('+1 minute');
        $this->hold($ledger, 'report', $clock->now()->modify('-1 hour'));

        // A planner that knows nothing of what came before it, which is what a restart is.
        $restarted = $this->scheduler($cache, $ledger, $clock, [$task], capacity: 1);
        $restarted->tick(true);

        $this->assertCount(1, $ledger->holdingProcess('default', 10), 'the execution it never started still counts');
        $this->reap($restarted);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testOneOccurrenceIsStartedByOneOfTwoPlanners(): void
    {
        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $task = RecurringTask::cron('* * * * *', static fn() => null)->withId('report');

        // Two planners with a checkpoint each, which is how both come to hold one occurrence.
        $first = $this->scheduler(new InMemoryCache(), $ledger, $clock, [$task]);
        $second = $this->scheduler(new InMemoryCache(), $ledger, $clock, [$task]);
        $first->tick();
        $second->tick();
        $clock->advance('+1 minute');

        $first->tick(true);
        $second->tick(true);

        $this->assertCount(1, $ledger->holdingProcess('default', 10), 'the claim is taken once');
        $this->assertFalse($second->hasRunningChildren());
        $this->reap($first);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testABacklogNobodyHasTakenOnDoesNotMakeATaskLookRunning(): void
    {
        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $cache = new InMemoryCache();
        $task = RecurringTask::cron('* * * * *', static fn() => null)->withId('report');

        $scheduler = $this->scheduler($cache, $ledger, $clock, [$task], capacity: 1);
        $scheduler->tick();
        $clock->advance('+1 minute');

        // More occurrences than a survey reads, none of them taken on by anybody: what a
        // catch-up leaves behind in a source with little room.
        $at = new DateTimeImmutable('2026-01-01 00:00:00+00:00');

        for ($minute = 1; $minute <= 1_001; ++$minute) {
            $owed = new ExecutionIdentity('default', 'backlog', $clock->now()->modify(sprintf('-%d minutes', $minute)));
            $ledger->admit($owed, 'revision', $at, $at->modify('+1 day'));
        }

        $due = $clock->now();
        $scheduler->tick(true);

        $record = $ledger->find(new ExecutionIdentity('default', 'report', $due));

        $this->assertNotNull($record);
        $this->assertSame(LaunchFact::Started, $record->launch, 'neither skipped nor turned away for room');
        $this->reap($scheduler);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testATaskThatCannotBeToldToBeRunningIsLeftDueRatherThanSkipped(): void
    {
        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $cache = new InMemoryCache();
        $task = RecurringTask::cron('* * * * *', static fn() => null)->withId('report');

        $scheduler = $this->scheduler($cache, $ledger, $clock, [$task]);
        $scheduler->tick();
        $clock->advance('+1 minute');

        // As many executions under way as a survey reads, none of them of this task. Whether
        // one past them is cannot be told.
        for ($minute = 1; $minute <= 1_000; ++$minute) {
            $this->hold($ledger, 'other', $clock->now()->modify(sprintf('-%d minutes', $minute)));
        }

        $due = new ExecutionIdentity('default', 'report', $clock->now());
        $scheduler->tick(true);

        $record = $ledger->find($due);

        $this->assertNotNull($record);
        $this->assertNull($record->outcome, 'nothing was written about a run nothing is known of');
        $this->assertSame(ExecutionPhase::Admitted, $record->phase);
        $this->assertFalse($scheduler->hasRunningChildren());

        // Still the schedule's to offer: with the others gone, it is started.
        foreach ($ledger->holdingProcess('default', 1_000) as $held) {
            $this->assertNotNull($held->process);
            $ledger->releaseProcess($held->identity, $held->authority, $held->process, null, $clock->now());
        }

        $scheduler->tick(true);

        $this->assertSame(LaunchFact::Started, $ledger->find($due)?->launch);
        $this->reap($scheduler);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testAListenerFailingBeforeTheRunDoesNotLeaveAClaimBehind(): void
    {
        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $task = RecurringTask::cron('* * * * *', static fn() => null)->withId('report');
        $schedule = (new Schedule())
            ->stateful(new InMemoryCache())
            ->ledger($ledger)
            ->capacity(1)
            ->task($task)
            ->before(static function (): void {
                throw new RuntimeException('The listener failed.');
            });

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $due = new ExecutionIdentity('default', 'report', $clock->now());

        try {
            $scheduler->tick(true);
            $this->fail('The failure of the listener is the tick\'s to report.');
        } catch (RuntimeException $error) {
            $this->assertSame('The listener failed.', $error->getMessage());
        }

        $record = $ledger->find($due);

        $this->assertNotNull($record);
        $this->assertSame(LaunchFact::ProvenNotStarted, $record->launch);
        $this->assertSame(ExecutionOutcome::Failed, $record->outcome);
        $this->assertSame([], $ledger->occupying('default', 10), 'no slot is held for a worker never started');
        $this->assertFalse($scheduler->hasRunningChildren());
    }

    public function testARunMadeInTheTickIsClaimedWithoutTakingASlot(): void
    {
        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $occupying = null;
        $task = RecurringTask::cron('* * * * *', static function () use ($ledger, &$occupying): void {
            $occupying = $ledger->occupying('default', 10);
        })->withId('report');

        $scheduler = $this->scheduler(new InMemoryCache(), $ledger, $clock, [$task], capacity: 1);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $due = new ExecutionIdentity('default', 'report', $clock->now());

        $this->assertSame(1, $scheduler->tick());

        $record = $ledger->find($due);

        $this->assertSame([], $occupying, 'the tick is not a worker');
        $this->assertNotNull($record);
        $this->assertSame(LaunchFact::ProvenNotStarted, $record->launch);
        $this->assertSame(ExecutionOutcome::Done, $record->outcome);
    }

    public function testWorkTheLedgerSaysIsDoneIsNotDoneAgainInTheTick(): void
    {
        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $cache = new InMemoryCache();
        $ran = 0;
        $task = RecurringTask::cron('* * * * *', static function () use (&$ran): void {
            ++$ran;
        })->withId('report');

        $scheduler = $this->scheduler($cache, $ledger, $clock, [$task]);
        $scheduler->tick();
        $clock->advance('+1 minute');

        // The run was made and written to the ledger, and the checkpoint never heard of it:
        // the occurrence comes round again with its outcome already recorded.
        $done = new ExecutionIdentity('default', 'report', $clock->now());
        $authority = ExecutionAuthority::forAttempt($done, 1);
        $ledger->admit($done, 'revision', $clock->now(), $clock->now()->modify('+1 day'));
        $ledger->claim($done, $authority, $clock->now());
        $ledger->recordOutcome($done, $authority, ExecutionOutcome::Done, $clock->now());

        $this->assertSame(0, $scheduler->tick());
        $this->assertSame(0, $scheduler->tick(), 'and the schedule has moved past it');
        $this->assertSame(0, $ran);
    }

    public function testAnOutcomeTheLedgerRefusesIsNotAcknowledged(): void
    {
        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $task = RecurringTask::cron('* * * * *', static function () use ($ledger, $clock): void {
            // Recovery gives the execution to another attempt while this one is at work.
            $identity = new ExecutionIdentity('default', 'report', $clock->now());
            $ledger->reauthorize($identity, ExecutionAuthority::forAttempt($identity, 1), $clock->now());
        })->withId('report');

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

        $schedule = (new Schedule())->stateful(new InMemoryCache())->ledger($ledger)->task($task);
        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, null, $logger);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $due = new ExecutionIdentity('default', 'report', $clock->now());

        $scheduler->tick();

        $record = $ledger->find($due);

        $this->assertNotNull($record);
        $this->assertNull($record->outcome, 'the attempt that was replaced does not write over its replacement');
        $this->assertSame(2, $record->attempt);
        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('The ledger refused what became of task', $logger->warnings[0]);
    }

    #[RequiresPhpExtension('pcntl')]
    #[RunInSeparateProcess]
    public function testAForkThatFailsRunsTheTaskHereOnceTheLedgerHasThatDown(): void
    {
        require_once __DIR__ . '/Support/refuse-fork.php';

        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $ran = 0;
        $task = RecurringTask::cron('* * * * *', static function () use (&$ran): void {
            ++$ran;
        })->withId('report');

        $scheduler = $this->scheduler(new InMemoryCache(), $ledger, $clock, [$task], capacity: 1);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $due = new ExecutionIdentity('default', 'report', $clock->now());

        $scheduler->tick(true);

        $record = $ledger->find($due);

        $this->assertSame(1, $ran);
        $this->assertSame(LaunchFact::ProvenNotStarted, $record?->launch);
        $this->assertSame(ExecutionOutcome::Done, $record->outcome);
        $this->assertSame([], $ledger->occupying('default', 10));
    }

    #[RequiresPhpExtension('pcntl')]
    #[RunInSeparateProcess]
    public function testAForkThatFailsDoesNotRunATaskTheLedgerHasGivenToAnotherAttempt(): void
    {
        require_once __DIR__ . '/Support/refuse-fork.php';

        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $logger = $this->warnings();
        $ran = 0;
        $task = RecurringTask::cron('* * * * *', static function () use (&$ran): void {
            ++$ran;
        })->withId('report');
        $schedule = (new Schedule())
            ->stateful(new InMemoryCache())
            ->ledger($ledger)
            ->task($task)
            // Recovery gives the execution to another attempt between the claim and the fork.
            ->before(static function () use ($ledger, $clock): void {
                $identity = new ExecutionIdentity('default', 'report', $clock->now());
                $ledger->reauthorize($identity, ExecutionAuthority::forAttempt($identity, 1), $clock->now());
            });

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, null, $logger);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $due = new ExecutionIdentity('default', 'report', $clock->now());

        $scheduler->tick(true);

        $record = $ledger->find($due);

        $this->assertSame(0, $ran, 'the run is the other attempt\'s to make');
        $this->assertSame(2, $record?->attempt);
        $this->assertSame(LaunchFact::None, $record->launch);
        $this->assertNull($record->outcome);
        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('The ledger refused that nothing was started for task', $logger->warnings[0]);
    }

    #[RequiresPhpExtension('pcntl')]
    #[RunInSeparateProcess]
    public function testAForkThatFailsDoesNotRunATaskTheLedgerCouldNotBeToldAbout(): void
    {
        require_once __DIR__ . '/Support/refuse-fork.php';

        $ledger = new InterceptedLedger();
        $clock = new TestClock();
        $ran = 0;
        $task = RecurringTask::cron('* * * * *', static function () use (&$ran): void {
            ++$ran;
        })->withId('report');
        $schedule = (new Schedule())->stateful(new InMemoryCache())->ledger($ledger)->task($task);

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $due = new ExecutionIdentity('default', 'report', $clock->now());
        $ledger->launchFailure = new RuntimeException('The ledger could not be written to.');

        try {
            $scheduler->tick(true);
            $this->fail('A launch that could not be written down is the tick\'s to report.');
        } catch (RuntimeException $error) {
            $this->assertSame('The ledger could not be written to.', $error->getMessage());
        }

        $this->assertSame(0, $ran);
        $this->assertNull($ledger->find($due)?->outcome);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testAWorkersOutcomeTheLedgerRefusesIsNotAcknowledged(): void
    {
        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $logger = $this->warnings();
        $task = RecurringTask::cron('* * * * *', static fn() => null)->withId('report');
        $schedule = (new Schedule())->stateful(new InMemoryCache())->ledger($ledger)->task($task);

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, null, $logger);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $due = new ExecutionIdentity('default', 'report', $clock->now());
        $scheduler->tick(true);

        // Recovery gives the execution to another attempt while the worker is at it.
        $ledger->reauthorize($due, ExecutionAuthority::forAttempt($due, 1), $clock->now());
        $this->reap($scheduler);

        $this->assertTheRefusedOutcomeLeftTheRunDue($scheduler, $ledger, $due, $logger);
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAWorkersOutcomeTheLedgerRefusesIsNotAcknowledgedOnTheWayOutEither(): void
    {
        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $logger = $this->warnings();
        $task = RecurringTask::cron('* * * * *', static function (): void {
            sleep(30);
        })->withId('report');
        $schedule = (new Schedule())->stateful(new InMemoryCache())->ledger($ledger)->task($task);

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, null, $logger);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $due = new ExecutionIdentity('default', 'report', $clock->now());

        try {
            $scheduler->tick(true);

            // Recovery gives the execution to another attempt while the worker is at it, and
            // the planner is stopped before the worker is through.
            $ledger->reauthorize($due, ExecutionAuthority::forAttempt($due, 1), $clock->now());
            $scheduler->stop();
            $scheduler->run(0.01);

            $this->assertFalse($scheduler->hasRunningChildren());
            $this->assertTheRefusedOutcomeLeftTheRunDue($scheduler, $ledger, $due, $logger);
        } finally {
            $this->kill($ledger->find($due)?->process?->pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    public function testAnAttemptIsNotStartedWhileTheOneBeforeHoldsItsProcess(): void
    {
        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $logger = $this->warnings();
        $task = RecurringTask::cron('* * * * *', static fn() => null)->withId('report');
        $schedule = (new Schedule())->stateful(new InMemoryCache())->ledger($ledger)->task($task);

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, null, $logger);
        $scheduler->tick();
        $clock->advance('+1 minute');

        // Started by a planner that is gone, and given to another attempt by recovery, which
        // has not yet seen the worker off.
        $due = $this->hold($ledger, 'report', $clock->now());
        $ledger->reauthorize($due, ExecutionAuthority::forAttempt($due, 1), $clock->now());

        $scheduler->tick(true);

        $record = $ledger->find($due);

        $this->assertFalse($scheduler->hasRunningChildren());
        $this->assertSame(ExecutionPhase::Admitted, $record?->phase);
        $this->assertNull($record->claimedAt);
        $this->assertSame(4242, $record->process?->pid);
        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('still holds the process of an earlier attempt', $logger->warnings[0]);

        $ledger->releaseProcess(
            $due,
            ExecutionAuthority::forAttempt($due, 2),
            new LaunchDescription('elsewhere', 4242, attempt: 1),
            null,
            $clock->now(),
        );

        $scheduler->tick(true);

        $record = $ledger->find($due);

        $this->assertSame(LaunchFact::Started, $record?->launch, 'the run left due is made once the process is given up');
        $this->assertSame(2, $record->process?->attempt);
        $this->reap($scheduler);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testAChildGivesBackTheLaunchTheLedgerAcceptedForIt(): void
    {
        $ledger = new InterceptedLedger();
        $clock = new TestClock();
        $task = RecurringTask::cron('* * * * *', static fn() => null)->withId('report');
        $schedule = (new Schedule())->stateful(new InMemoryCache())->ledger($ledger)->task($task);

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);
        $this->reap($scheduler);

        $this->assertCount(1, $ledger->launches);
        $this->assertCount(1, $ledger->releases);
        $this->assertSame($ledger->launches[0]->record?->process, $ledger->releases[0]);
        $this->assertSame(1, $ledger->releases[0]->attempt);
        $this->assertSame([], $ledger->holdingProcess('default', 10));
    }

    #[RequiresPhpExtension('pcntl')]
    public function testAChildNamesTheLaunchTheLedgerAcceptedForItWhereTheRecordHoldsAnotherOfTheSameHostAndPid(): void
    {
        $ledger = new InterceptedLedger();
        $clock = new TestClock();
        $task = RecurringTask::cron('* * * * *', static fn() => null)->withId('report');
        $schedule = (new Schedule())->stateful(new InMemoryCache())->ledger($ledger)->task($task);

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $due = new ExecutionIdentity('default', 'report', $clock->now());
        $scheduler->tick(true);

        $accepted = $this->launchAgainOnTheSameHostAndPid($ledger, $due, $clock->now());
        $this->reap($scheduler);

        // Refused, the record being another attempt's by now. What is established is which
        // process the child named.
        $this->assertCount(2, $ledger->releases, 'the one that made room for the other launch, and the child\'s');
        $this->assertSame($accepted, $ledger->releases[1]);
        $this->assertSame(1, $ledger->releases[1]->attempt);
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAChildStoppedOnTheWayOutGivesBackTheLaunchTheLedgerAcceptedForIt(): void
    {
        $ledger = new InterceptedLedger();
        $clock = new TestClock();
        $task = RecurringTask::cron('* * * * *', static function (): void {
            sleep(30);
        })->withId('report');
        $schedule = (new Schedule())->stateful(new InMemoryCache())->ledger($ledger)->task($task);

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);
        $scheduler->tick();
        $clock->advance('+1 minute');

        try {
            $scheduler->tick(true);
            $scheduler->stop();
            $scheduler->run(0.01);

            $this->assertFalse($scheduler->hasRunningChildren());
            $this->assertCount(1, $ledger->launches);
            $this->assertCount(1, $ledger->releases);
            $this->assertSame($ledger->launches[0]->record?->process, $ledger->releases[0]);
            $this->assertSame(1, $ledger->releases[0]->attempt);
            $this->assertSame([], $ledger->holdingProcess('default', 10));
        } finally {
            $this->kill(($ledger->launches[0] ?? null)?->record?->process?->pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAChildStoppedOnTheWayOutNamesTheLaunchTheLedgerAcceptedForItToo(): void
    {
        $ledger = new InterceptedLedger();
        $clock = new TestClock();
        $task = RecurringTask::cron('* * * * *', static function (): void {
            sleep(30);
        })->withId('report');
        $schedule = (new Schedule())->stateful(new InMemoryCache())->ledger($ledger)->task($task);

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $due = new ExecutionIdentity('default', 'report', $clock->now());

        try {
            $scheduler->tick(true);

            $accepted = $this->launchAgainOnTheSameHostAndPid($ledger, $due, $clock->now());
            $scheduler->stop();
            $scheduler->run(0.01);

            $this->assertFalse($scheduler->hasRunningChildren());
            $this->assertCount(2, $ledger->releases, 'the one that made room for the other launch, and the child\'s');
            $this->assertSame($accepted, $ledger->releases[1]);
            $this->assertSame(1, $ledger->releases[1]->attempt);
        } finally {
            $this->kill(($ledger->launches[0] ?? null)?->record?->process?->pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    public function testAChildWhoseLaunchTheLedgerDidNotTakeGivesNothingBack(): void
    {
        $ledger = new InterceptedLedger();
        $clock = new TestClock();
        $task = RecurringTask::cron('* * * * *', static fn() => null)->withId('report');
        $schedule = (new Schedule())->stateful(new InMemoryCache())->ledger($ledger)->task($task);

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $due = new ExecutionIdentity('default', 'report', $clock->now());
        $ledger->launchFailure = new RuntimeException('The ledger could not be written to.');

        try {
            $scheduler->tick(true);
            $this->fail('A launch that could not be written down is the tick\'s to report.');
        } catch (RuntimeException $error) {
            $this->assertSame('The ledger could not be written to.', $error->getMessage());
        }

        $ledger->launchFailure = null;
        $this->reap($scheduler);

        $this->assertSame([], $ledger->releases, 'no process is named that the ledger never accepted');
        $this->assertSame(ExecutionOutcome::Done, $ledger->find($due)?->outcome);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testAChildStillRunningCountsWhateverALaggingReadSays(): void
    {
        $ledger = new InMemoryLedger();
        $queries = new StaleLedgerQueries($ledger);
        $clock = new TestClock();
        $task = RecurringTask::cron('* * * * *', static fn() => null)->withId('report')
            ->withOverlap(Overlap::Allow);
        $schedule = (new Schedule())
            ->stateful(new InMemoryCache())
            ->ledger($ledger, $queries)
            ->capacity(1)
            ->task($task);

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);

        $this->assertCount(1, $ledger->holdingProcess('default', 10));

        // The read side has not heard of the child yet, and the planner that started it has.
        $clock->advance('+1 minute');
        $scheduler->tick(true);

        $this->assertCount(1, $ledger->holdingProcess('default', 10), 'the one slot is still taken');
        $this->reap($scheduler);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testAChildCollectedGivesItsRoomBackWhateverALaggingReadSays(): void
    {
        $ledger = new InMemoryLedger();
        $queries = new StaleLedgerQueries($ledger);
        $clock = new TestClock();
        $task = RecurringTask::cron('* * * * *', static fn() => null)->withId('report')
            ->withOverlap(Overlap::Allow);
        $schedule = (new Schedule())
            ->stateful(new InMemoryCache())
            ->ledger($ledger, $queries)
            ->capacity(1)
            ->task($task);

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);

        // The read side shows the child holding its process, and goes on showing it after the
        // planner has collected the child and given the process back.
        $queries->fallBehind();
        $this->reap($scheduler);
        $this->assertSame([], $ledger->holdingProcess('default', 10));

        $clock->advance('+1 minute');
        $due = new ExecutionIdentity('default', 'report', $clock->now());
        $scheduler->tick(true);

        $this->assertSame(LaunchFact::Started, $ledger->find($due)?->launch, 'the room came back with the child');
        $this->reap($scheduler);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testTheLoopWaitsBeforeAskingAgainForRoomItWasRefused(): void
    {
        $ledger = new InMemoryLedger();
        // The time of day, moved by hand: the loop sleeps for as long as its clock says it has.
        // It runs at the pace of the real one from ten seconds into a minute, so that the test
        // never has a second run fall due because the minute turned while it was waiting.
        $clock = new class implements ClockInterface {
            public int $ahead = 0;
            private readonly float $since;

            public function __construct()
            {
                $this->since = microtime(true);
            }

            public function now(): DateTimeImmutable
            {
                $elapsed = (int) round((microtime(true) - $this->since) * 1_000_000);

                return (new DateTimeImmutable('2026-01-01 00:00:10+00:00'))
                    ->modify(sprintf('+%d seconds +%d microseconds', $this->ahead, $elapsed));
            }
        };
        /** @var Scheduler|null $scheduler */
        $scheduler = null;

        $logger = new class extends AbstractLogger {
            /** @var list<float> */
            public array $refusedAt = [];
            public ?Scheduler $scheduler = null;

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (!str_contains((string) $message, 'has no room')) {
                    return;
                }

                $this->refusedAt[] = microtime(true);

                if (count($this->refusedAt) > 1) {
                    $this->scheduler?->stop();
                }
            }
        };

        $task = RecurringTask::cron('* * * * *', static fn() => null)->withId('report');
        $schedule = (new Schedule())->stateful(new InMemoryCache())->ledger($ledger)->capacity(1)->task($task);
        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock, null, $logger);
        $logger->scheduler = $scheduler;

        $scheduler->tick();
        $clock->ahead = 60;
        $this->hold($ledger, 'other', $clock->now()->modify('-1 hour'));

        $scheduler->run(0.01);

        $this->assertCount(2, $logger->refusedAt);
        $this->assertGreaterThan(0.9, $logger->refusedAt[1] - $logger->refusedAt[0], 'a run left due is not asked about again at once');
    }

    private function hold(InMemoryLedger $ledger, string $taskId, DateTimeImmutable $occurrence): ExecutionIdentity
    {
        $identity = new ExecutionIdentity('default', $taskId, $occurrence);
        $authority = ExecutionAuthority::forAttempt($identity, 1);
        $at = new DateTimeImmutable('2026-01-01 00:00:00+00:00');

        $ledger->admit($identity, 'revision', $at, $at->modify('+1 day'));
        $ledger->claim($identity, $authority, $at);
        $ledger->recordLaunch($identity, $authority, LaunchFact::Started, new LaunchDescription('elsewhere', 4242), $at);

        return $identity;
    }

    /**
     * Gives the execution a child was started for to another attempt and records a launch for
     * that one with the host and the pid of the child: what the record holds from then on
     * matches the child in both and is not the launch the ledger accepted for it.
     *
     * @return LaunchDescription The launch the ledger accepted for the child.
     */
    private function launchAgainOnTheSameHostAndPid(
        InterceptedLedger $ledger,
        ExecutionIdentity $due,
        DateTimeImmutable $at,
    ): LaunchDescription {
        $accepted = $ledger->launches[0]->record?->process;

        $this->assertNotNull($accepted);

        $first = ExecutionAuthority::forAttempt($due, 1);
        $second = ExecutionAuthority::forAttempt($due, 2);
        $ledger->releaseProcess($due, $first, $accepted, null, $at);
        $ledger->reauthorize($due, $first, $at);
        $ledger->claim($due, $second, $at);
        $ledger->recordLaunch($due, $second, LaunchFact::Started, new LaunchDescription($accepted->host, $accepted->pid), $at);

        $this->assertSame(2, $ledger->find($due)?->process?->attempt);

        return $accepted;
    }

    /**
     * What is left of a worker's run whose outcome the ledger refused because recovery had given
     * the execution to another attempt: nothing written over that attempt, and an occurrence
     * the schedule has not moved past.
     *
     * @param AbstractLogger&object{warnings: list<string>} $logger
     */
    private function assertTheRefusedOutcomeLeftTheRunDue(
        Scheduler $scheduler,
        InMemoryLedger $ledger,
        ExecutionIdentity $due,
        AbstractLogger $logger,
    ): void {
        $record = $ledger->find($due);

        $this->assertNotNull($record);
        $this->assertNull($record->outcome, 'the attempt that was replaced does not write over its replacement');
        $this->assertSame(2, $record->attempt);
        $this->assertTrue($record->holdsProcess(), 'and its process is the new attempt\'s to give up');
        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('The ledger refused what became of task', $logger->warnings[0]);

        // Offered again, and answered from the ledger, which has it waiting on the process of
        // the attempt before.
        $this->assertSame(1, $scheduler->tick(true));
        $this->assertFalse($scheduler->hasRunningChildren());
        $this->assertCount(2, $logger->warnings);
        $this->assertStringContainsString('still holds the process of an earlier attempt', $logger->warnings[1]);
    }

    /**
     * Ends a task process a test started and did not get to stop, so that one failing early
     * does not leave it behind. Only a child of this process that is still running is
     * signalled: a pid already collected is not this test's any more.
     */
    private function kill(?int $pid): void
    {
        if (null === $pid || 0 !== pcntl_waitpid($pid, $status, WNOHANG)) {
            return;
        }

        posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);
    }

    /**
     * @param list<RecurringTask> $tasks
     */
    private function scheduler(
        InMemoryCache $cache,
        InMemoryLedger $ledger,
        TestClock $clock,
        array $tasks,
        ?int $capacity = null,
    ): Scheduler {
        $schedule = (new Schedule())->stateful($cache)->ledger($ledger)->task(...$tasks);

        if (null !== $capacity) {
            $schedule->capacity($capacity);
        }

        return new Scheduler([$schedule], new CallableTaskHandler(), $clock);
    }

    /**
     * A logger that keeps the warnings it was given.
     *
     * @return AbstractLogger&object{warnings: list<string>}
     */
    private function warnings(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (LogLevel::WARNING === $level) {
                    $this->warnings[] = (string) $message;
                }
            }
        };
    }

    private function reap(Scheduler $scheduler): void
    {
        while ($scheduler->hasRunningChildren()) {
            $scheduler->reapChildren();
            usleep(10_000);
        }
    }
}
