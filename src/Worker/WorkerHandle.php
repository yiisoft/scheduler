<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Worker;

use Yiisoft\Scheduler\Ledger\LaunchDescription;
use Yiisoft\Scheduler\Ledger\ProcessObservation;

use function fclose;
use function fwrite;
use function hrtime;
use function is_resource;
use function proc_close;
use function proc_get_status;
use function proc_terminate;
use function substr;

/**
 * One worker process the planner launched, and the planner's only way to reach it.
 *
 * The scope it owns is that process and nothing else. Whatever the worker starts in turn is
 * the worker's: stopping the worker asks it to stop them, and a descendant that escapes that
 * is not claimed to be contained by anything here.
 */
final class WorkerHandle
{
    private const SIGTERM = 15;
    private const SIGKILL = 9;

    private ?ProcessObservation $observation = null;
    private bool $closed = false;

    /**
     * @param resource $process
     * @param resource|null $input
     * @param array{running: bool, signaled: bool, termsig: int, exitcode: int}|null $exited What
     * `proc_get_status()` said of a process already gone when it was first asked, which is the
     * only time it says.
     */
    public function __construct(
        private $process,
        private $input,
        public readonly int $pid,
        public readonly LaunchDescription $description,
        /** When the process was started, by the monotonic clock: not when its task began. */
        public readonly int|float $launchedAt = 0,
        ?array $exited = null,
    ) {
        if (null !== $exited) {
            $this->observation = self::observe($exited);
            $this->close();
        }
    }

    public function __destruct()
    {
        $this->closeInput();
    }

    /**
     * Hands the worker its envelope, which is what lets it go on.
     *
     * Only once its launch is durably recorded: a worker checks the ledger for the very
     * process it is, and finds nothing to agree with before the launch is written.
     *
     * @return bool Whether all of it was written. A worker that went away before reading it
     * leaves the rest unwritten, and the handle is then only good for collecting it.
     */
    public function send(WorkerEnvelope $envelope): bool
    {
        if (!is_resource($this->input)) {
            return false;
        }

        $data = $envelope->encode();

        while ('' !== $data) {
            $written = @fwrite($this->input, $data);

            if (false === $written || 0 === $written) {
                $this->closeInput();

                return false;
            }

            $data = substr($data, $written);
        }

        $this->closeInput();

        return true;
    }

    /**
     * Lets the worker go without an envelope, which it reads as the launch being given up:
     * it ends without building anything of the application.
     */
    public function abandon(): void
    {
        $this->closeInput();
    }

    /**
     * What was seen of the process once it is gone, or null while it is still running.
     *
     * The exit status can only be read once, so it is kept here once it is.
     */
    public function poll(): ?ProcessObservation
    {
        if (null !== $this->observation) {
            return $this->observation;
        }

        if ($this->closed) {
            return $this->observation = new ProcessObservation();
        }

        $status = proc_get_status($this->process);

        if ($status['running']) {
            return null;
        }

        $this->observation = self::observe($status);
        $this->close();

        return $this->observation;
    }

    public function isRunning(): bool
    {
        return null === $this->poll();
    }

    /** Asks the worker to stop, which it may take its time over. */
    public function terminate(): void
    {
        if (null === $this->poll()) {
            proc_terminate($this->process, self::SIGTERM);
        }
    }

    /** Stops the worker without asking. */
    public function kill(): void
    {
        if (null === $this->poll()) {
            proc_terminate($this->process, self::SIGKILL);
        }
    }

    /** How long the worker has been running, in seconds since its launch. */
    public function age(): float
    {
        return (hrtime(true) - $this->launchedAt) / 1e9;
    }

    /**
     * @param array{running: bool, signaled: bool, termsig: int, exitcode: int} $status
     */
    private static function observe(array $status): ProcessObservation
    {
        return match (true) {
            $status['signaled'] => new ProcessObservation(signal: $status['termsig']),
            $status['exitcode'] >= 0 => new ProcessObservation(exitCode: $status['exitcode']),
            default => new ProcessObservation(),
        };
    }

    private function closeInput(): void
    {
        if (is_resource($this->input)) {
            @fclose($this->input);
        }

        $this->input = null;
    }

    private function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->closeInput();

        if (is_resource($this->process)) {
            proc_close($this->process);
        }
    }
}
