<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Worker;

use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\Exception\WorkerLaunchException;

use function is_executable;
use function is_resource;
use function sprintf;
use function str_contains;
use function proc_get_status;
use function proc_open;
use function stream_set_blocking;

/**
 * Starts worker processes with a configured command. Not derived from `PHP_BINARY`, which would
 * drop the planner's `-d` flags. Run without a shell, so the pid is the worker's own.
 */
final class WorkerLauncher
{
    /** @var non-empty-list<string> */
    private readonly array $command;

    /**
     * @param list<string> $command The program and its arguments, e.g.
     * `['/usr/bin/php', '-d', 'memory_limit=512M', '/app/yii', 'schedule:worker']`.
     * @param array<string, string>|null $environment
     */
    public function __construct(
        array $command,
        private readonly ?string $workingDirectory = null,
        private readonly ?array $environment = null,
    ) {
        if ([] === $command) {
            throw new LogicException('A worker command must name the program to run.');
        }

        foreach ($command as $part) {
            if ('' === $part) {
                throw new LogicException('Every part of a worker command must be a non-empty string.');
            }
        }

        $this->command = $command;
    }

    /**
     * @throws WorkerLaunchException When the process could not be started, so nothing ran.
     */
    public function launch(): WorkerHandle
    {
        $program = $this->command[0];

        // Before PHP 8.4, proc_open() succeeds for a missing program and the child exits 127.
        if (str_contains($program, '/') && !is_executable($program)) {
            throw new WorkerLaunchException(sprintf('The worker program "%s" is not an executable file.', $program));
        }

        $pipes = [];

        $process = @proc_open(
            $this->command,
            [0 => ['pipe', 'r']],
            $pipes,
            $this->workingDirectory,
            $this->environment,
        );

        if (!is_resource($process)) {
            throw new WorkerLaunchException('The worker process could not be started.');
        }

        $status = proc_get_status($process);
        $input = $pipes[0] ?? null;

        if (is_resource($input)) {
            stream_set_blocking($input, true);
        }

        return new WorkerHandle(
            $process,
            $input,
            $status['pid'],
            ProcessDescriber::describe($status['pid']),
            $status['running'] ? null : $status,
        );
    }
}
