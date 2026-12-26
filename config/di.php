<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Console\Application;
use Yiisoft\Scheduler\Clock\SystemClock;
use Yiisoft\Scheduler\Command\WorkerCommand;
use Yiisoft\Scheduler\Handler\CallableTaskHandler;
use Yiisoft\Scheduler\Handler\ConsoleTaskHandler;
use Yiisoft\Scheduler\Handler\QueueTaskHandler;
use Yiisoft\Scheduler\Handler\TaskHandlerInterface;
use Yiisoft\Scheduler\Schedule;
use Yiisoft\Scheduler\Scheduler;
use Yiisoft\Queue\QueueProducerInterface;
use Yiisoft\Scheduler\RecurringTask;
use Yiisoft\Scheduler\Ledger\LedgerCommandInterface;
use Yiisoft\Scheduler\Ledger\LedgerQueryInterface;
use Yiisoft\Scheduler\Worker\WorkerLauncher;

/** @var array{'yiisoft/scheduler': array{tasks: iterable<RecurringTask>, workerCommand?: list<string>|null, revision?: string|null}} $params */

return [
    ClockInterface::class => SystemClock::class,

    TaskHandlerInterface::class => static function (ContainerInterface $container): TaskHandlerInterface {
        // The application running the commands is registered under the yiisoft/yii-console class
        // name. Asking the container for the Symfony class it extends first would not find it:
        // where undefined classes are autowired, that builds a new application without any
        // command. The Symfony class is the fallback, for an application registered as one.
        $application = null;

        foreach (['Yiisoft\\Yii\\Console\\Application', Application::class] as $id) {
            if ($container->has($id)) {
                /** @var mixed $application */
                $application = $container->get($id);

                break;
            }
        }

        // Each handler takes what it knows and passes on the rest, so the chain is built from
        // the back: callables always, console commands when there is an application to run
        // them, messages when there is a producer to push them to.
        $handler = new CallableTaskHandler();

        if ($application instanceof Application) {
            $handler = new ConsoleTaskHandler($application, $handler);
        }

        if (interface_exists(QueueProducerInterface::class) && $container->has(QueueProducerInterface::class)) {
            /** @var QueueProducerInterface $producer */
            $producer = $container->get(QueueProducerInterface::class);

            return new QueueTaskHandler($producer, $handler);
        }

        return $handler;
    },

    // Built from what gets the ledger, the schedule and the handler rather than from the
    // scheduler: a worker reads its envelope and asks the ledger before any of the rest exists.
    WorkerCommand::class => static function (ContainerInterface $container): WorkerCommand {
        /** @var ClockInterface $clock */
        $clock = $container->get(ClockInterface::class);
        /** @var LoggerInterface|null $logger */
        $logger = $container->has(LoggerInterface::class) ? $container->get(LoggerInterface::class) : null;

        return new WorkerCommand(
            static function () use ($container): ?LedgerCommandInterface {
                /** @var mixed $ledger */
                $ledger = $container->has(LedgerCommandInterface::class)
                    ? $container->get(LedgerCommandInterface::class)
                    : null;

                return $ledger instanceof LedgerCommandInterface && $ledger instanceof LedgerQueryInterface
                    ? $ledger
                    : null;
            },
            static function (string $name) use ($container): ?Schedule {
                /** @var Scheduler $scheduler */
                $scheduler = $container->get(Scheduler::class);

                return $scheduler->getSchedules()[$name] ?? null;
            },
            static function () use ($container): TaskHandlerInterface {
                /** @var TaskHandlerInterface $handler */
                $handler = $container->get(TaskHandlerInterface::class);

                return $handler;
            },
            $clock,
            $logger,
        );
    },

    Scheduler::class => static function (ContainerInterface $container) use ($params): Scheduler {
        $schedule = new Schedule();

        // "schedule:run" exits between runs and can only tell what already ran from a persisted
        // checkpoint, so the schedule is made stateful as soon as the application has a cache.
        if ($container->has(CacheInterface::class)) {
            /** @var CacheInterface $cache */
            $cache = $container->get(CacheInterface::class);
            $schedule->stateful($cache);
        }

        if ($container->has(LedgerCommandInterface::class)) {
            /** @var mixed $ledger */
            $ledger = $container->get(LedgerCommandInterface::class);

            if ($ledger instanceof LedgerCommandInterface && $ledger instanceof LedgerQueryInterface) {
                $schedule->ledger($ledger);
            }
        }

        // What the application deployed, where it says so: every occurrence is admitted under it,
        // and a worker runs one only where it loads the schedule at the same revision.
        $revision = $params['yiisoft/scheduler']['revision'] ?? null;

        if (null !== $revision) {
            $schedule->revision($revision);
        }

        foreach ($params['yiisoft/scheduler']['tasks'] as $task) {
            $schedule->task($task);
        }

        /** @var TaskHandlerInterface $handler */
        $handler = $container->get(TaskHandlerInterface::class);
        /** @var ClockInterface $clock */
        $clock = $container->get(ClockInterface::class);
        /** @var EventDispatcherInterface|null $dispatcher */
        $dispatcher = $container->has(EventDispatcherInterface::class)
            ? $container->get(EventDispatcherInterface::class)
            : null;
        /** @var LoggerInterface|null $logger */
        $logger = $container->has(LoggerInterface::class) ? $container->get(LoggerInterface::class) : null;

        $command = $params['yiisoft/scheduler']['workerCommand'] ?? null;
        $workers = null === $command ? null : new WorkerLauncher($command);

        return new Scheduler([$schedule], $handler, $clock, $dispatcher, $logger, $workers);
    },
];
