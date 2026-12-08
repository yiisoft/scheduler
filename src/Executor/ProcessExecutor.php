<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Executor;

use ArrayObject;
use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\Exception\RuntimeException;
use Yiisoft\Scheduler\TaskContext;

use function array_replace;
use function function_exists;
use function getenv;
use function hrtime;
use function is_resource;
use function pcntl_signal;
use function pcntl_signal_dispatch;
use function pcntl_signal_get_handler;
use function posix_getpid;
use function posix_kill;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function sprintf;
use function usleep;

use const DIRECTORY_SEPARATOR;
use const PHP_INT_MAX;
use const SIG_DFL;
use const SIGKILL;
use const SIGTERM;

/**
 * Runs a {@see ProcessCommand} in a process of its own and waits for it to finish.
 *
 * The program and its arguments are handed to the operating system as a list, so no shell reads
 * them and nothing in an argument is expanded, quoted away or split.
 *
 * What the program writes goes to the null device rather than to the scheduler's own output,
 * which would otherwise mix the two, and rather than to a pipe this would have to keep draining
 * while the program runs. A program exiting with a code other than zero is a failed task,
 * reported the way a console command that exits non-zero is.
 *
 * A task process the scheduler forked is stopped with SIGTERM when the daemon shuts down, and
 * the program is stopped with it: the signal is passed on to the program, and the task process
 * ends of it once the program has. That takes ext-pcntl and ext-posix, and is done only where
 * a SIGTERM would end this process; one handling the signal itself, as the daemon running its
 * tasks one after another does, waits for the program as before.
 *
 * The wait that follows a SIGTERM passed on is five seconds at most, and the program is killed
 * when they are over. It is the same wherever the SIGTERM found this process, a task process
 * of the daemon, a tick run from cron or a call made by hand: the last two have no scheduler
 * above them to end the wait. Under the daemon a program that ignores SIGTERM is killed with
 * its task process as well: the scheduler signals the process group the task process makes
 * for itself, and goes on watching the group once the task process has ended, so what a
 * program started is killed too. One started where the two extensions are missing, or on
 * Windows, outlives its task process.
 *
 * There is no time limit on a run nobody asked to stop: how long a task may run is the
 * business of the scheduler that starts it rather than of this executor.
 */
final class ProcessExecutor implements ExecutorInterface
{
    /**
     * How long a program is given to stop once the SIGTERM was passed on to it, before it is
     * killed. The time a shutdown of the scheduler gives its task processes.
     */
    private const TERMINATION_TIMEOUT_SECONDS = 5;

    public function execute(CommandInterface $command, TaskContext $context): mixed
    {
        if (!$command instanceof ProcessCommand) {
            throw new LogicException(
                sprintf('This executor runs "%s" commands, and was given "%s".', ProcessCommand::class, $command::class),
            );
        }

        return $this->run($command->getCommandLine(), $command->getEnvironment(), $command->getWorkingDirectory());
    }

    /**
     * @param non-empty-list<string> $commandLine
     * @param array<string, string> $environment
     */
    private function run(array $commandLine, array $environment, ?string $workingDirectory): int
    {
        $null = '\\' === DIRECTORY_SEPARATOR ? 'nul' : '/dev/null';

        // Input included: a program that reads from the terminal nobody is at would otherwise
        // wait for an answer that never comes.
        $descriptors = [
            0 => ['file', $null, 'r'],
            1 => ['file', $null, 'w'],
            2 => ['file', $null, 'w'],
        ];

        // An empty array would be the whole environment of the child rather than nothing added
        // to it, so what this process has is passed along explicitly when there is something to
        // add to it, and left alone when there is not.
        $inherited = [] === $environment ? null : array_replace(getenv(), $environment);

        // A SIGTERM would end this process where it stands and leave the program running, so
        // it is held until the program has been sent one too. Only where this process would
        // die of the signal: a handler of its own is left to decide for itself.
        $stopsWithThisProcess = self::diesOfTermination();
        $state = new ArrayObject(['terminated' => false]);

        if ($stopsWithThisProcess) {
            pcntl_signal(SIGTERM, static function () use ($state): void {
                $state['terminated'] = true;
            });
        }

        try {
            $pipes = [];
            $process = @proc_open($commandLine, $descriptors, $pipes, $workingDirectory, $inherited);

            if (!is_resource($process)) {
                throw new RuntimeException(sprintf('Unable to start "%s".', $commandLine[0]));
            }

            if ($stopsWithThisProcess) {
                [$exitCode, $signal] = self::awaitPassingOnTermination($process, $state);
            } else {
                [$exitCode, $signal] = [proc_close($process), null];
            }
        } finally {
            if ($stopsWithThisProcess) {
                pcntl_signal(SIGTERM, SIG_DFL);

                // The program is gone, so this process ends the way it was asked to.
                if (true === $state['terminated']) {
                    posix_kill(posix_getpid(), SIGTERM);
                }
            }
        }

        if (null !== $signal) {
            throw new RuntimeException(sprintf('The "%s" program was terminated by signal %d.', $commandLine[0], $signal));
        }

        // The code alone would pass for the result of a successful run, and only the program
        // goes into the message: it ends up in logs, where the arguments may not belong.
        if (0 !== $exitCode) {
            throw new RuntimeException(sprintf('The "%s" program exited with code %d.', $commandLine[0], $exitCode));
        }

        return $exitCode;
    }

    /**
     * Whether a SIGTERM ends this process, and whether there is the means to hold one.
     */
    private static function diesOfTermination(): bool
    {
        return function_exists('pcntl_signal')
            && function_exists('pcntl_signal_get_handler')
            && function_exists('pcntl_signal_dispatch')
            && function_exists('posix_kill')
            && function_exists('posix_getpid')
            && SIG_DFL === pcntl_signal_get_handler(SIGTERM);
    }

    /**
     * Waits for the program, sending it the SIGTERM this process was sent while it waits, and
     * a SIGKILL once it has had its time to stop.
     *
     * @param resource $process
     * @param ArrayObject<string, bool> $state Whether a SIGTERM arrived, under "terminated".
     *
     * @return array{int, int|null} The exit code, and the signal that ended the program if one did.
     */
    private static function awaitPassingOnTermination($process, ArrayObject $state): array
    {
        $killAt = null;

        while (true) {
            pcntl_signal_dispatch();

            if (null === $killAt && true === $state['terminated']) {
                proc_terminate($process, SIGTERM);
                $killAt = hrtime(true) + self::TERMINATION_TIMEOUT_SECONDS * 1_000_000_000;
            }

            // Nobody else may be there to end the wait for a program that does not stop.
            if (null !== $killAt && hrtime(true) >= $killAt) {
                proc_terminate($process, SIGKILL);
                $killAt = PHP_INT_MAX;
            }

            $status = proc_get_status($process);

            if (!$status['running']) {
                break;
            }

            usleep(10_000);
        }

        proc_close($process);

        return [$status['exitcode'], $status['signaled'] ? $status['termsig'] : null];
    }
}
