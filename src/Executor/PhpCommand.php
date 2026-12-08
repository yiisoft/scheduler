<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Executor;

use Yiisoft\Scheduler\Exception\LogicException;

use function array_is_list;
use function get_debug_type;
use function implode;
use function in_array;
use function is_string;
use function preg_match;
use function sprintf;
use function str_contains;
use function var_export;

use const PHP_BINARY;

/**
 * A PHP script to run in a process of its own.
 *
 * The binary is the one running the scheduler unless another is named, so a console entry point
 * started this way is the same PHP as the one that planned it. The binary is all that is taken
 * from the scheduler: the options it was itself started with are not passed on, and the ones
 * the script needs are given here. The script and its arguments are passed through as written,
 * exactly as {@see ProcessCommand} passes them: this is a PHP process, not a shell command line.
 */
final class PhpCommand implements CommandInterface
{
    private const OPTIONS = ['-n', '--no-php-ini'];
    private const OPTIONS_TAKING_A_VALUE = ['-c', '--php-ini', '-d', '--define', '-z', '--zend-extension'];

    /**
     * @param string $script The script to run, as a path.
     * @param array<array-key, mixed> $arguments The arguments for the script.
     * @param string|null $binary The PHP binary, or null for the one running this process.
     * @param array<array-key, mixed> $options Arguments for PHP itself, of the ones that set up the run of the script: `-c`, `-d`, `-n` and `-z`, or the same by their long names.
     * @param array<array-key, mixed> $environment Environment variables added to the ones inherited.
     * @param string|null $workingDirectory The directory to run in, or null for the current one.
     */
    public function __construct(
        private readonly string $script,
        private readonly array $arguments = [],
        private readonly ?string $binary = null,
        private readonly array $options = [],
        private readonly array $environment = [],
        private readonly ?string $workingDirectory = null,
    ) {
        if ('' === $script || str_contains($script, "\0")) {
            throw new LogicException('The script to run cannot be empty or hold a NUL byte.');
        }

        // Checked here rather than left to the program this resolves to: unpacked between the
        // options and the script, a list with gaps in its keys would arrive there in order.
        if (!array_is_list($arguments)) {
            throw new LogicException('The arguments of a script are an ordered list.');
        }

        foreach ($arguments as $position => $argument) {
            if (!is_string($argument)) {
                throw new LogicException(
                    sprintf(
                        'Argument %d is of type "%s"; arguments are passed to the script as strings.',
                        $position,
                        get_debug_type($argument),
                    ),
                );
            }
        }

        if (null !== $binary && ('' === $binary || str_contains($binary, "\0"))) {
            throw new LogicException('The PHP binary cannot be empty or hold a NUL byte.');
        }

        if (!array_is_list($options)) {
            throw new LogicException('The arguments for PHP itself are an ordered list.');
        }

        self::assertOptionsRunTheScript($options);

        // Everything else is the same as a program and its arguments, and is checked there once
        // rather than twice here.
        $this->resolve();
    }

    public function __toString(): string
    {
        $description = sprintf('php(%s', var_export($this->script, true));

        foreach ($this->arguments as $argument) {
            $description .= ' ' . var_export($argument, true);
        }

        if (null !== $this->binary) {
            $description .= sprintf(', binary %s', var_export($this->binary, true));
        }

        // The options and the environment are each a field of their own, closed where it ends,
        // so nothing held by one can read as an entry of the other.
        if ([] !== $this->options) {
            $options = [];

            foreach ($this->options as $option) {
                $options[] = var_export($option, true);
            }

            $description .= sprintf(', options(%s)', implode(' ', $options));
        }

        if ([] !== $this->environment) {
            /** @var array<string, string> $environment The constructor took nothing else. */
            $environment = $this->environment;

            $description .= sprintf(', environment(%s)', ProcessCommand::describeEnvironment($environment));
        }

        if (null !== $this->workingDirectory) {
            $description .= sprintf(', in %s', var_export($this->workingDirectory, true));
        }

        return $description . ')';
    }

    /**
     * The same command as a program to run, with the PHP binary in front of the script.
     *
     * The binary is read as the command is resolved rather than as it is declared: a command
     * handed to a worker process is run by the PHP that worker is, not by the one that wrote it
     * down.
     */
    public function resolve(): ProcessCommand
    {
        // "-f" names the script however it is written, so a relative path beginning with a "-"
        // is opened rather than read as an option of PHP's own, and "--" ends PHP's options so
        // that the arguments after it are the script's whatever they look like.
        return new ProcessCommand(
            $this->binary ?? PHP_BINARY,
            [...$this->options, '-f', $this->script, '--', ...$this->arguments],
            $this->environment,
            $this->workingDirectory,
        );
    }

    /**
     * PHP started with `-v`, `-l`, `-r` and the like does something other than run the script
     * and still exits with zero, which would pass for a run of the task. Only the options that
     * set up the run are taken, each a whole argument: PHP reads `-nv` as `-n` and `-v`.
     *
     * @param list<mixed> $options
     */
    private static function assertOptionsRunTheScript(array $options): void
    {
        $expectsValue = null;

        foreach ($options as $option) {
            if (!is_string($option)) {
                throw new LogicException('The arguments for PHP itself are strings.');
            }

            if (null !== $expectsValue) {
                $expectsValue = null;

                continue;
            }

            if (in_array($option, self::OPTIONS_TAKING_A_VALUE, true)) {
                $expectsValue = $option;

                continue;
            }

            if (in_array($option, self::OPTIONS, true) || 1 === preg_match('/^-[cdz]./s', $option)) {
                continue;
            }

            throw new LogicException(
                sprintf(
                    'The arguments for PHP itself are %s, with their values: they set up the run of the script, and "%s" is not one of them.',
                    implode(', ', [...self::OPTIONS, ...self::OPTIONS_TAKING_A_VALUE]),
                    $option,
                ),
            );
        }

        if (null !== $expectsValue) {
            throw new LogicException(sprintf('The PHP option "%s" needs a value after it.', $expectsValue));
        }
    }
}
