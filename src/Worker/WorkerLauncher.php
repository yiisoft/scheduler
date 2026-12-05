<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Worker;

use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\Exception\WorkerLaunchException;

use function hrtime;
use function is_executable;
use function is_resource;
use function sprintf;
use function str_contains;
use function proc_get_status;
use function proc_open;
use function stream_set_blocking;

/**
 * Starts fresh worker processes with a command the application configures.
 *
 * Configured rather than derived from the running planner: `PHP_BINARY` and the planner's own
 * script would drop the ini settings and flags the planner was started with, and the worker
 * would come up under a different runtime than the one it is meant to share. The command is
 * the application's entrypoint for workers, a console command or a plain script alike, and is
 * given its envelope on standard input once the launch is recorded.
 *
 * Run without a shell, so the pid it reports is the worker's own and not a shell's around it.
 * Standard output and error are the planner's.
 */
final class WorkerLauncher
{
    /** @var non-empty-list<string> */
    private readonly array $command;

    /**
     * @param list<string> $command The program and its arguments, e.g.
     * `['/usr/bin/php', '-d', 'memory_limit=512M', '/app/yii', 'schedule:worker']`.
     * @param string|null $workingDirectory Where to start it, the planner's own by default.
     * @param array<string, string>|null $environment Its environment, the planner's by default.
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
     * Starts a worker, which then waits for its envelope.
     *
     * @throws WorkerLaunchException When the process could not be started, which proves that
     * nothing ran: there is no process to have run anything.
     */
    public function launch(): WorkerHandle
    {
        $program = $this->command[0];

        // PHP 8.1 to 8.3 start a program that is not there anyway and report its absence as
        // an exit code of the child; told apart here, a missing program is the launch that
        // provably never began, which is what it is.
        if (str_contains($program, '/') && !is_executable($program)) {
            throw new WorkerLaunchException(sprintf('The worker program "%s" is not an executable file.', $program));
        }

        $pipes = [];
        $launchedAt = hrtime(true);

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
            $launchedAt,
            // The exit code can be read only once, and a worker that is already gone has just
            // had it read here.
            $status['running'] ? null : $status,
        );
    }
}
