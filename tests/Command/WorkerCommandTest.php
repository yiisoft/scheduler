<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Command;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Yiisoft\Scheduler\Command\WorkerCommand;
use Yiisoft\Scheduler\Handler\CallableTaskHandler;
use Yiisoft\Scheduler\Ledger\ExecutionIdentity;
use Yiisoft\Scheduler\Ledger\ExecutionOutcome;
use Yiisoft\Scheduler\Ledger\InMemoryLedger;
use Yiisoft\Scheduler\Ledger\LaunchFact;
use Yiisoft\Scheduler\RecurringTask;
use Yiisoft\Scheduler\Schedule;
use Yiisoft\Scheduler\Scheduler;
use Yiisoft\Scheduler\Tests\Support\TestClock;
use Yiisoft\Scheduler\Worker\ProcessDescriber;
use Yiisoft\Scheduler\Worker\Worker;
use Yiisoft\Scheduler\Worker\WorkerEnvelope;

use function fopen;
use function fwrite;
use function getmypid;
use function rewind;

final class WorkerCommandTest extends TestCase
{
    public function testRunsTheExecutionItIsHandedOnItsInput(): void
    {
        $ran = 0;
        $ledger = new InMemoryLedger();
        $clock = new TestClock();
        $schedule = (new Schedule())
            ->ledger($ledger)
            ->task(RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                ++$ran;
            })->withId('report'));

        $identity = new ExecutionIdentity('default', 'report', new DateTimeImmutable('2026-01-01 00:01:00+00:00'));
        $record = $ledger->admit($identity, $schedule->getRevision(), $clock->now(), $clock->now()->modify('+1 hour'));
        $ledger->claim($identity, $record->authority, $clock->now());
        $launch = $ledger->recordLaunch(
            $identity,
            $record->authority,
            LaunchFact::Started,
            ProcessDescriber::describe((int) getmypid()),
            $clock->now(),
        );
        $this->assertNotNull($launch->record);

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), $clock);
        $tester = new CommandTester(new WorkerCommand($scheduler, $this->input(WorkerEnvelope::forRecord($launch->record)->encode())));

        $this->assertSame(Worker::EXIT_DONE, $tester->execute([]));
        $this->assertSame(1, $ran);
        $this->assertSame(ExecutionOutcome::Done, $ledger->find($identity)?->outcome);
    }

    public function testUnreadableEnvelopeEndsTheWorkerBeforeTheSchedulerIsAsked(): void
    {
        $scheduler = new Scheduler([new Schedule()], new CallableTaskHandler(), new TestClock());
        $tester = new CommandTester(new WorkerCommand($scheduler, $this->input('{"v": 1}')));

        $this->assertSame(Worker::EXIT_INVALID_ENVELOPE, $tester->execute([]));
        $this->assertStringContainsString('must have exactly the fields', $tester->getDisplay());
    }

    public function testScheduleWithoutALedgerHasNothingForAWorkerToRun(): void
    {
        $schedule = (new Schedule())->task(RecurringTask::cron('* * * * *', static fn() => null)->withId('report'));
        $record = (new InMemoryLedger())->admit(
            new ExecutionIdentity('default', 'report', new DateTimeImmutable('2026-01-01 00:01:00+00:00')),
            $schedule->getRevision(),
            new DateTimeImmutable(),
            new DateTimeImmutable('+1 hour'),
        );

        $scheduler = new Scheduler([$schedule], new CallableTaskHandler(), new TestClock());
        $tester = new CommandTester(new WorkerCommand($scheduler, $this->input(WorkerEnvelope::forRecord($record)->encode())));

        $this->assertSame(Worker::EXIT_CONFIGURATION_CHANGED, $tester->execute([]));
    }

    /**
     * @return resource
     */
    private function input(string $data)
    {
        $stream = fopen('php://memory', 'w+b');
        $this->assertIsResource($stream);
        fwrite($stream, $data);
        rewind($stream);

        return $stream;
    }
}
