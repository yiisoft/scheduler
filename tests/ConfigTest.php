<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests;

use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\CommandLoader\FactoryCommandLoader;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Yiisoft\Queue\Message\GenericMessage;
use Yiisoft\Queue\Message\MessageInterface;
use Yiisoft\Queue\MessageStatus;
use Yiisoft\Db\Sqlite\Connection;
use Yiisoft\Db\Sqlite\Driver;
use Yiisoft\Queue\QueueProducerInterface;
use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\Exception\RuntimeException as SchedulerRuntimeException;
use Yiisoft\Scheduler\Ledger\DbLedger;
use Yiisoft\Scheduler\Ledger\InMemoryLedger;
use Yiisoft\Scheduler\Ledger\LedgerCommandInterface;
use Yiisoft\Scheduler\Handler\CallableTaskHandler;
use Yiisoft\Scheduler\Handler\QueueTaskHandler;
use Yiisoft\Scheduler\Handler\TaskHandlerInterface;
use Yiisoft\Scheduler\RecurringTask;
use Yiisoft\Scheduler\Scheduler;
use Yiisoft\Scheduler\TaskContext;
use Yiisoft\Scheduler\Trigger\CronExpressionTrigger;
use Yiisoft\Scheduler\Tests\Support\InMemoryCache;
use Yiisoft\Scheduler\Tests\Support\StubContainer;
use Yiisoft\Scheduler\Tests\Support\TestClock;

use function dirname;
use function microtime;
use function usleep;

use const PHP_BINARY;

final class ConfigTest extends TestCase
{
    public function testCronStyleInvocationsRunTasksEveryMinute(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $ran = 0;

        $container = new StubContainer([
            ClockInterface::class => $clock,
            TaskHandlerInterface::class => new CallableTaskHandler(),
            CacheInterface::class => $cache,
        ]);

        $factory = $this->schedulerFactory([
            RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                ++$ran;
            }),
        ]);

        // Every invocation is a separate process, as a "* * * * * php yii schedule:run" entry is.
        $factory($container)->tick();

        for ($minute = 0; $minute < 10; ++$minute) {
            $clock->advance('+1 minute');
            $factory($container)->tick();
        }

        $this->assertSame(10, $ran);
    }

    public function testCronStyleInvocationsRunAnIntervalLongerThanTheTimeBetweenThem(): void
    {
        $cache = new InMemoryCache();
        $clock = new TestClock();
        $ran = 0;

        $container = new StubContainer([
            ClockInterface::class => $clock,
            TaskHandlerInterface::class => new CallableTaskHandler(),
            CacheInterface::class => $cache,
        ]);

        $factory = $this->schedulerFactory([
            RecurringTask::every('10 minutes', static function () use (&$ran): void {
                ++$ran;
            }),
        ]);

        // Every idle invocation moves the checkpoint on, which must not move the next run with it.
        $factory($container)->tick();

        for ($minute = 0; $minute < 60; ++$minute) {
            $clock->advance('+1 minute');
            $factory($container)->tick();
        }

        $this->assertSame(6, $ran);
    }

    public function testScheduleIsStatelessWithoutACacheInTheContainer(): void
    {
        $container = new StubContainer([
            ClockInterface::class => new TestClock(),
            TaskHandlerInterface::class => new CallableTaskHandler(),
        ]);

        $scheduler = $this->schedulerFactory([])($container);

        $this->assertFalse($scheduler->getSchedules()['default']->isStateful());
    }

    public function testScheduleKeepsTheLedgerOfTheContainer(): void
    {
        $ledger = new InMemoryLedger();
        $container = new StubContainer([
            ClockInterface::class => new TestClock(),
            TaskHandlerInterface::class => new CallableTaskHandler(),
            LedgerCommandInterface::class => $ledger,
        ]);

        $scheduler = $this->schedulerFactory([])($container);

        $this->assertSame($ledger, $scheduler->getSchedules()['default']->getLedger());
    }

    public function testDueTasksGoToTheConfiguredWorkerCommand(): void
    {
        $clock = new TestClock();
        $ledger = new DbLedger(new Connection(new Driver('sqlite::memory:')));
        $ledger->createTable();
        $container = new StubContainer([
            ClockInterface::class => $clock,
            TaskHandlerInterface::class => new CallableTaskHandler(),
            // A ledger a worker could read from a process of its own. One kept in this
            // process's memory would have the tasks run here instead.
            LedgerCommandInterface::class => $ledger,
        ]);

        $ran = 0;
        $params = require dirname(__DIR__) . '/config/params.php';
        $params['yiisoft/scheduler']['tasks'] = [
            RecurringTask::cron('* * * * *', static function () use (&$ran): void {
                ++$ran;
            }),
        ];
        // A worker that ends at once without recording anything, which is enough to tell that
        // the task went to it rather than running here.
        $params['yiisoft/scheduler']['workerCommand'] = [PHP_BINARY, '-r', 'exit(5);'];

        /** @var Closure(ContainerInterface): Scheduler $factory */
        $factory = $this->loadDefinitions($params)[Scheduler::class];
        $scheduler = $factory($container);

        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);

        $this->assertTrue($scheduler->hasRunningChildren());

        $this->expectException(SchedulerRuntimeException::class);
        $this->expectExceptionMessage('The worker process exited with code 5 without recording an outcome.');

        try {
            $deadline = microtime(true) + 15;

            while ($scheduler->hasRunningChildren() && microtime(true) < $deadline) {
                $scheduler->reapChildren();
                usleep(10_000);
            }
        } finally {
            $this->assertSame(0, $ran);
        }
    }

    public function testConsoleCommandTaskRunsInTheApplicationOfTheContainer(): void
    {
        $command = new class ('report:daily') extends Command {
            public int $ran = 0;

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                ++$this->ran;

                return Command::SUCCESS;
            }
        };

        $application = new Application();
        $application->setAutoExit(false);
        $application->setCommandLoader(new FactoryCommandLoader(['report:daily' => static fn() => $command]));

        $container = new StubContainer([
            'Yiisoft\\Yii\\Console\\Application' => $application,
        ]);

        $handler = $this->handlerFactory()($container);
        $handler->handle('report:daily', $this->context());

        $this->assertSame(1, $command->ran);
    }

    public function testConsoleCommandTaskRunsInASymfonyApplicationOfTheContainer(): void
    {
        $command = new class ('report:daily') extends Command {
            public int $ran = 0;

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                ++$this->ran;

                return Command::SUCCESS;
            }
        };

        $application = new Application();
        $application->setAutoExit(false);
        $application->setCommandLoader(new FactoryCommandLoader(['report:daily' => static fn() => $command]));

        $handler = $this->handlerFactory()(new StubContainer([Application::class => $application]));
        $handler->handle('report:daily', $this->context());

        $this->assertSame(1, $command->ran);
    }

    public function testACommandTaskIsRefusedWithoutAnApplicationInTheContainer(): void
    {
        $handler = $this->handlerFactory()(new StubContainer());

        $this->assertInstanceOf(CallableTaskHandler::class, $handler);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('a string task is the name of a console command');

        $handler->handle('report:daily', $this->context());
    }

    public function testMessageTaskIsPushedAndCommandTaskStillRunsWithAQueueProducer(): void
    {
        $command = new class ('report:daily') extends Command {
            public int $ran = 0;

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                ++$this->ran;

                return Command::SUCCESS;
            }
        };

        $application = new Application();
        $application->setAutoExit(false);
        $application->setCommandLoader(new FactoryCommandLoader(['report:daily' => static fn() => $command]));

        $producer = new class implements QueueProducerInterface {
            /** @var list<MessageInterface> */
            public array $pushed = [];

            public function push(MessageInterface $message): MessageInterface
            {
                $this->pushed[] = $message;

                return $message;
            }

            public function status(string|int $id): MessageStatus
            {
                return MessageStatus::WAITING;
            }

            public function getQueueName(): string
            {
                return 'default';
            }
        };

        $container = new StubContainer([
            'Yiisoft\\Yii\\Console\\Application' => $application,
            QueueProducerInterface::class => $producer,
        ]);

        $handler = $this->handlerFactory()($container);

        $this->assertInstanceOf(QueueTaskHandler::class, $handler);

        $handler->handle('report:daily', $this->context());
        $handler->handle(GenericMessage::fromPayload('metrics.collect', []), $this->context());

        $this->assertSame(1, $command->ran);
        $this->assertCount(1, $producer->pushed);
    }

    private function context(): TaskContext
    {
        return new TaskContext('default', 'task', new CronExpressionTrigger('* * * * *'), new DateTimeImmutable(), null);
    }

    /**
     * @return Closure(ContainerInterface): TaskHandlerInterface
     */
    private function handlerFactory(): Closure
    {
        /** @var Closure(ContainerInterface): TaskHandlerInterface */
        return $this->loadDefinitions(require dirname(__DIR__) . '/config/params.php')[TaskHandlerInterface::class];
    }

    /**
     * @param list<RecurringTask> $tasks
     *
     * @return Closure(ContainerInterface): Scheduler
     */
    private function schedulerFactory(array $tasks): Closure
    {
        $params = require dirname(__DIR__) . '/config/params.php';
        $params['yiisoft/scheduler']['tasks'] = $tasks;

        $definitions = $this->loadDefinitions($params);

        /** @var Closure(ContainerInterface): Scheduler */
        return $definitions[Scheduler::class];
    }

    /**
     * @param array<string, mixed> $params Read by the configuration file from the scope including it.
     *
     * @return array<string, mixed>
     */
    private function loadDefinitions(array $params): array
    {
        return require dirname(__DIR__) . '/config/di.php';
    }
}
