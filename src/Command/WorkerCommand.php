<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Yiisoft\Scheduler\Exception\InvalidWorkerEnvelopeException;
use Yiisoft\Scheduler\Scheduler;
use Yiisoft\Scheduler\Worker\Worker;
use Yiisoft\Scheduler\Worker\WorkerEnvelope;

use function defined;
use function fopen;
use function sprintf;

use const STDIN;

/**
 * Runs one due task in this process, as the worker `schedule:work` started for it.
 *
 * Not meant to be run by hand: the run it is given on standard input has to be one the ledger
 * holds as launched in this very process, and nothing else is run. Configure it as the worker
 * command of the scheduler, with whatever PHP flags the application needs.
 */
#[AsCommand('schedule:worker', 'Runs one due task as a worker of schedule:work. Not meant to be run by hand.')]
final class WorkerCommand extends Command
{
    /**
     * @param resource|null $input Where the envelope is read from, standard input by default.
     */
    public function __construct(
        private readonly Scheduler $scheduler,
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

        return $this->scheduler->work($envelope);
    }
}
