<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Worker;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Yiisoft\Scheduler\Handler\CallableTaskHandler;
use Yiisoft\Scheduler\Handler\TaskHandlerInterface;
use Yiisoft\Scheduler\Ledger\ExecutionIdentity;
use Yiisoft\Scheduler\Ledger\ExecutionOutcome;
use Yiisoft\Scheduler\Ledger\ExecutionRecord;
use Yiisoft\Scheduler\Ledger\InMemoryLedger;
use Yiisoft\Scheduler\Ledger\LaunchDescription;
use Yiisoft\Scheduler\Ledger\LaunchFact;
use Yiisoft\Scheduler\RecurringTask;
use Yiisoft\Scheduler\Schedule;
use Yiisoft\Scheduler\TaskContext;
use Yiisoft\Scheduler\Tests\Support\TestClock;
use Yiisoft\Scheduler\Tests\Support\TestLogger;
use Yiisoft\Scheduler\Worker\ProcessDescriber;
use Yiisoft\Scheduler\Worker\Worker;
use Yiisoft\Scheduler\Worker\WorkerEnvelope;

use function getmypid;
use function json_decode;
use function json_encode;

/**
 * The checks a worker makes before it runs anything, in this process: the ledger is an
 * in-memory one, and the launch it agrees with is one recorded for this very process.
 */
final class WorkerTest extends TestCase
{
    private InMemoryLedger $ledger;
    private TestClock $clock;
    private int $schedulesBuilt = 0;
    private int $handlersBuilt = 0;
    /** @var list<TaskContext> */
    private array $ran = [];

    protected function setUp(): void
    {
        $this->ledger = new InMemoryLedger();
        $this->clock = new TestClock();
    }

    public function testRunsTheExecutionTheLedgerHoldsAsLaunchedInThisProcess(): void
    {
        $record = $this->launched();

        $this->assertSame(Worker::EXIT_DONE, $this->work(WorkerEnvelope::forRecord($record)));

        $this->assertCount(1, $this->ran);
        $this->assertSame('report', $this->ran[0]->taskId);
        $this->assertEquals($record->identity->occurrence, $this->ran[0]->triggeredAt);

        $after = $this->ledger->find($record->identity);

        $this->assertNotNull($after);
        $this->assertSame(ExecutionOutcome::Done, $after->outcome);
        $this->assertNotNull($after->launchedAt);
        $this->assertNotNull($after->startedAt, 'written before the work began');
    }

    public function testFailingTaskIsRecordedAsFailed(): void
    {
        $record = $this->launched();
        $handler = new class implements TaskHandlerInterface {
            public function handle(mixed $task, TaskContext $context): mixed
            {
                throw new RuntimeException('boom');
            }
        };

        $exit = (new Worker($this->ledger, $this->clock))->run(
            WorkerEnvelope::forRecord($record),
            fn(): Schedule => $this->schedule(),
            static fn(): TaskHandlerInterface => $handler,
        );

        $this->assertSame(Worker::EXIT_FAILED, $exit);
        $this->assertSame(ExecutionOutcome::Failed, $this->ledger->find($record->identity)?->outcome);
    }

    public function testExecutionNeverAdmittedIsRefused(): void
    {
        $record = $this->launched();
        $other = new InMemoryLedger();

        $exit = (new Worker($other, $this->clock))->run(
            WorkerEnvelope::forRecord($record),
            fn(): Schedule => $this->schedule(),
            fn(): TaskHandlerInterface => $this->handler(),
        );

        $this->assertSame(Worker::EXIT_REJECTED, $exit);
        $this->assertNothingBuilt();
    }

    public function testEnvelopeOfAReplacedAttemptIsRefused(): void
    {
        $record = $this->launched();
        $this->ledger->reauthorize($record->identity, $record->authority, $this->clock->now());

        $this->assertSame(Worker::EXIT_REJECTED, $this->work(WorkerEnvelope::forRecord($record)));
        $this->assertNothingBuilt();
    }

    public function testExecutionWhoseLaunchIsNotRecordedYetIsRefused(): void
    {
        $record = $this->admitted();
        $this->ledger->claim($record->identity, $record->authority, $this->clock->now());

        $this->assertSame(Worker::EXIT_REJECTED, $this->work(WorkerEnvelope::forRecord($record)));
        $this->assertNothingBuilt();
    }

    public function testExecutionLaunchedInAnotherProcessIsRefused(): void
    {
        $own = ProcessDescriber::describe((int) getmypid());
        $record = $this->launched(process: new LaunchDescription($own->host, (int) getmypid() + 1));

        $this->assertSame(Worker::EXIT_REJECTED, $this->work(WorkerEnvelope::forRecord($record)));
        $this->assertNothingBuilt();
    }

    public function testExecutionWithAnOutcomeAlreadyIsRefused(): void
    {
        $record = $this->launched();
        $this->ledger->recordOutcome($record->identity, $record->authority, ExecutionOutcome::Done, $this->clock->now());

        $this->assertSame(Worker::EXIT_REJECTED, $this->work(WorkerEnvelope::forRecord($record)));
        $this->assertNothingBuilt();
    }

    public function testEnvelopeNamingAnotherRevisionIsRefused(): void
    {
        $record = $this->launched();

        /** @var array<string, mixed> $data */
        $data = json_decode(WorkerEnvelope::forRecord($record)->encode(), true);
        $envelope = WorkerEnvelope::decode((string) json_encode([...$data, 'revision' => 'another']));

        $this->assertSame(Worker::EXIT_REJECTED, $this->work($envelope));
        $this->assertNothingBuilt();
    }

    public function testConfigurationThatChangedSinceAdmissionRunsNothing(): void
    {
        $record = $this->launched();

        $exit = (new Worker($this->ledger, $this->clock))->run(
            WorkerEnvelope::forRecord($record),
            fn(): Schedule => $this->schedule()->revision('release-42'),
            fn(): TaskHandlerInterface => $this->handler(),
        );

        $this->assertSame(Worker::EXIT_CONFIGURATION_CHANGED, $exit);
        $this->assertSame(0, $this->handlersBuilt);
        $this->assertSame([], $this->ran);
        // Left for recovery, which may still run it under the revision that admitted it.
        $this->assertNull($this->ledger->find($record->identity)?->outcome);
    }

    public function testScheduleWithoutANamedRevisionRunsNothing(): void
    {
        // Admitted by a planner that named no revision either, so the two read the same: the
        // revision worked out from the tasks, which another deployment of them would also have.
        $admitted = $this->ledger->admit(
            new ExecutionIdentity('default', 'report', new DateTimeImmutable('2026-01-01 00:01:00+00:00')),
            $this->unnamed()->getRevision(),
            $this->clock->now(),
            $this->clock->now()->modify('+1 hour'),
        );
        $record = $this->launched($admitted);
        $logger = new TestLogger();

        $exit = (new Worker($this->ledger, $this->clock, $logger))->run(
            WorkerEnvelope::forRecord($record),
            fn(): Schedule => $this->unnamed(),
            fn(): TaskHandlerInterface => $this->handler(),
        );

        $this->assertSame(Worker::EXIT_CONFIGURATION_CHANGED, $exit);
        $this->assertSame(0, $this->handlersBuilt);
        $this->assertSame([], $this->ran);
        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('no revision named with Schedule::revision()', $logger->warnings[0]);

        $after = $this->ledger->find($record->identity);

        $this->assertNotNull($after);
        $this->assertNull($after->outcome);
        $this->assertNull($after->startedAt, 'refused before the start of the work was recorded');
    }

    public function testScheduleThatIsNotThereRunsNothing(): void
    {
        $record = $this->launched();

        $exit = (new Worker($this->ledger, $this->clock))->run(
            WorkerEnvelope::forRecord($record),
            static fn(): ?Schedule => null,
            fn(): TaskHandlerInterface => $this->handler(),
        );

        $this->assertSame(Worker::EXIT_CONFIGURATION_CHANGED, $exit);
        $this->assertSame(0, $this->handlersBuilt);
    }

    private function work(WorkerEnvelope $envelope): int
    {
        return (new Worker($this->ledger, $this->clock))->run(
            $envelope,
            function (string $name): Schedule {
                ++$this->schedulesBuilt;

                return $this->schedule();
            },
            fn(): TaskHandlerInterface => $this->handler(),
        );
    }

    private function assertNothingBuilt(): void
    {
        $this->assertSame(0, $this->schedulesBuilt, 'The schedule was built before the ledger agreed.');
        $this->assertSame(0, $this->handlersBuilt, 'The handler was built before the ledger agreed.');
        $this->assertSame([], $this->ran);
    }

    private function schedule(): Schedule
    {
        return $this->unnamed()->revision('release-41');
    }

    /** The schedule as an application that named no revision would build it. */
    private function unnamed(): Schedule
    {
        return (new Schedule())->task(
            RecurringTask::cron('* * * * *', function (TaskContext $context): void {
                $this->ran[] = $context;
            })->withId('report'),
        );
    }

    private function handler(): TaskHandlerInterface
    {
        ++$this->handlersBuilt;

        return new CallableTaskHandler();
    }

    private function admitted(): ExecutionRecord
    {
        return $this->ledger->admit(
            new ExecutionIdentity('default', 'report', new DateTimeImmutable('2026-01-01 00:01:00+00:00')),
            $this->schedule()->getRevision(),
            $this->clock->now(),
            $this->clock->now()->modify('+1 hour'),
        );
    }

    private function launched(?ExecutionRecord $record = null, ?LaunchDescription $process = null): ExecutionRecord
    {
        $record ??= $this->admitted();
        $this->ledger->claim($record->identity, $record->authority, $this->clock->now());
        $result = $this->ledger->recordLaunch(
            $record->identity,
            $record->authority,
            LaunchFact::Started,
            $process ?? ProcessDescriber::describe((int) getmypid()),
            $this->clock->now(),
        );

        $this->assertNotNull($result->record);

        return $result->record;
    }
}
