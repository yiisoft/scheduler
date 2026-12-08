<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Closure;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Yiisoft\Scheduler\Exception\InvalidWorkerEnvelopeException;
use Yiisoft\Scheduler\Handler\TaskHandlerInterface;
use Yiisoft\Scheduler\Ledger\LedgerCommandInterface;
use Yiisoft\Scheduler\Ledger\LedgerQueryInterface;
use Yiisoft\Scheduler\Schedule;
use Yiisoft\Scheduler\Worker\Worker;
use Yiisoft\Scheduler\Worker\WorkerEnvelope;

use function defined;
use function fopen;
use function sprintf;

use const STDIN;

/**
 * The worker entrypoint `schedule:work` starts. Reads its envelope from standard input.
 *
 * Given how to get the ledger, the schedule and the handler rather than the things themselves,
 * and asks for them in that order: the envelope is read first, the ledger is asked whether the
 * run is this process's, and only a worker it agrees to has its schedule and its task services
 * built.
 */
#[AsCommand('schedule:worker', 'Runs one due task as a worker of schedule:work. Not meant to be run by hand.')]
final class WorkerCommand extends Command
{
    /**
     * @param Closure(): ((LedgerCommandInterface&LedgerQueryInterface)|null) $ledger The ledger
     * the planner keeps, or null where the application has none.
     * @param Closure(string): ?Schedule $schedule Builds the schedule of the given name.
     * @param Closure(): TaskHandlerInterface $handler Builds the handler the task runs with.
     * @param resource|null $input Standard input by default.
     */
    public function __construct(
        private readonly Closure $ledger,
        private readonly Closure $schedule,
        private readonly Closure $handler,
        private readonly ClockInterface $clock,
        private readonly ?LoggerInterface $logger = null,
        private $input = null,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $stream = $this->input ?? (defined('STDIN') ? STDIN : fopen('php://stdin', 'rb'));

        try {
            $envelope = WorkerEnvelope::read($stream);
        } catch (InvalidWorkerEnvelopeException $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

            return Worker::EXIT_INVALID_ENVELOPE;
        }

        $ledger = ($this->ledger)();

        if (null === $ledger) {
            $output->writeln('<error>A worker needs the ledger its planner keeps, and none is configured here.</error>');

            return Worker::EXIT_CONFIGURATION_CHANGED;
        }

        return (new Worker($ledger, $this->clock, $this->logger))->run($envelope, $this->schedule, $this->handler);
    }
}
