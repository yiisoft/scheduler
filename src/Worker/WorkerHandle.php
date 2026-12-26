<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Worker;

use Yiisoft\Scheduler\Ledger\LaunchDescription;
use Yiisoft\Scheduler\Ledger\ProcessObservation;

use function fclose;
use function fwrite;
use function is_resource;
use function proc_close;
use function proc_get_status;
use function proc_terminate;
use function substr;

/**
 * A worker process the planner launched. It owns that process only, not what the worker starts.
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
     * @param array{running: bool, signaled: bool, termsig: int, exitcode: int}|null $exited The
     * status of a process already gone at launch, whose exit code cannot be read again.
     */
    public function __construct(
        private $process,
        private $input,
        public readonly int $pid,
        public readonly LaunchDescription $description,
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
     * Sent only once the launch is recorded, since the worker checks the ledger for itself.
     *
     * @return bool Whether all of it was written.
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

    /** Closes the input without an envelope, so the worker ends without building anything. */
    public function abandon(): void
    {
        $this->closeInput();
    }

    /** What was seen of the process once it is gone, or null while it is running. */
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

    public function terminate(): void
    {
        if (null === $this->poll()) {
            proc_terminate($this->process, self::SIGTERM);
        }
    }

    public function kill(): void
    {
        if (null === $this->poll()) {
            proc_terminate($this->process, self::SIGKILL);
        }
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
