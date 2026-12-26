<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Command;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Yiisoft\Scheduler\Command\WorkerCommand;
use Yiisoft\Scheduler\Handler\CallableTaskHandler;
use Yiisoft\Scheduler\Handler\TaskHandlerInterface;
use Yiisoft\Scheduler\Ledger\ExecutionIdentity;
use Yiisoft\Scheduler\Ledger\ExecutionOutcome;
use Yiisoft\Scheduler\Ledger\InMemoryLedger;
use Yiisoft\Scheduler\Ledger\LaunchFact;
use Yiisoft\Scheduler\RecurringTask;
use Yiisoft\Scheduler\Schedule;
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
            ->revision('release-41')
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

        $tester = new CommandTester($this->command(
            $ledger,
            $schedule,
            $clock,
            WorkerEnvelope::forRecord($launch->record)->encode(),
        ));

        $this->assertSame(Worker::EXIT_DONE, $tester->execute([]));
        $this->assertSame(1, $ran);
        $this->assertSame(ExecutionOutcome::Done, $ledger->find($identity)?->outcome);
    }

    public function testUnreadableEnvelopeEndsTheWorkerBeforeAnythingIsBuilt(): void
    {
        $built = [];
        $command = new WorkerCommand(
            static function () use (&$built): ?InMemoryLedger {
                $built[] = 'ledger';

                return null;
            },
            static function () use (&$built): ?Schedule {
                $built[] = 'schedule';

                return null;
            },
            static function () use (&$built): TaskHandlerInterface {
                $built[] = 'handler';

                return new CallableTaskHandler();
            },
            new TestClock(),
            null,
            $this->input('{"v": 1}'),
        );
        $tester = new CommandTester($command);

        $this->assertSame(Worker::EXIT_INVALID_ENVELOPE, $tester->execute([]));
        $this->assertStringContainsString('must have exactly the fields', $tester->getDisplay());
        $this->assertSame([], $built);
    }

    public function testARunTheLedgerRefusesBuildsNeitherTheScheduleNorTheHandler(): void
    {
        $built = [];
        $ledger = new InMemoryLedger();
        $schedule = (new Schedule())
            ->revision('release-41')
            ->task(RecurringTask::cron('* * * * *', static fn() => null)->withId('report'));
        $identity = new ExecutionIdentity('default', 'report', new DateTimeImmutable('2026-01-01 00:01:00+00:00'));
        // Admitted and never launched, which is not a run a worker is let to make.
        $record = $ledger->admit($identity, $schedule->getRevision(), new DateTimeImmutable(), new DateTimeImmutable('+1 hour'));

        $command = new WorkerCommand(
            static fn(): InMemoryLedger => $ledger,
            static function () use (&$built, $schedule): Schedule {
                $built[] = 'schedule';

                return $schedule;
            },
            static function () use (&$built): TaskHandlerInterface {
                $built[] = 'handler';

                return new CallableTaskHandler();
            },
            new TestClock(),
            null,
            $this->input(WorkerEnvelope::forRecord($record)->encode()),
        );

        $this->assertSame(Worker::EXIT_REJECTED, (new CommandTester($command))->execute([]));
        $this->assertSame([], $built);
    }

    public function testAnApplicationWithoutALedgerHasNothingForAWorkerToRun(): void
    {
        $schedule = (new Schedule())
            ->revision('release-41')
            ->task(RecurringTask::cron('* * * * *', static fn() => null)->withId('report'));
        $record = (new InMemoryLedger())->admit(
            new ExecutionIdentity('default', 'report', new DateTimeImmutable('2026-01-01 00:01:00+00:00')),
            $schedule->getRevision(),
            new DateTimeImmutable(),
            new DateTimeImmutable('+1 hour'),
        );

        $tester = new CommandTester($this->command(null, $schedule, new TestClock(), WorkerEnvelope::forRecord($record)->encode()));

        $this->assertSame(Worker::EXIT_CONFIGURATION_CHANGED, $tester->execute([]));
    }

    private function command(?InMemoryLedger $ledger, Schedule $schedule, TestClock $clock, string $envelope): WorkerCommand
    {
        return new WorkerCommand(
            static fn(): ?InMemoryLedger => $ledger,
            static fn(string $name): ?Schedule => $schedule->getName() === $name ? $schedule : null,
            static fn(): TaskHandlerInterface => new CallableTaskHandler(),
            $clock,
            null,
            $this->input($envelope),
        );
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
