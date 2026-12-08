<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Executor;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\Executor\CallableCommand;
use Yiisoft\Scheduler\Executor\PhpCommand;
use Yiisoft\Scheduler\Executor\ProcessCommand;
use Yiisoft\Scheduler\RecurringTask;
use Yiisoft\Scheduler\Tests\Support\CountingCommand;
use Yiisoft\Scheduler\Tests\Support\OtherCountingCommand;

use function sprintf;

use const PHP_BINARY;

/**
 * What a command is before anything runs it: a value that refuses what it cannot carry, and
 * says what it is well enough for a task to be told apart from another.
 */
final class CommandTest extends TestCase
{
    /**
     * @return iterable<string, array{callable(): mixed, string}>
     */
    public static function refusedCommands(): iterable
    {
        yield 'no program' => [static fn() => new ProcessCommand(''), 'The program to run cannot be empty'];
        yield 'NUL in the program' => [static fn() => new ProcessCommand("php\0"), 'cannot hold a NUL byte'];
        yield 'arguments out of order' => [
            static fn() => new ProcessCommand('php', [1 => '-v']),
            'arguments of a program are an ordered list',
        ];
        yield 'an argument that is not a string' => [
            static fn() => new ProcessCommand('php', [17]),
            'Argument 0 is of type "int"',
        ];
        yield 'NUL in an argument' => [static fn() => new ProcessCommand('php', ["-v\0"]), 'Argument 0 cannot hold'];
        yield 'an environment variable with no name' => [
            static fn() => new ProcessCommand('php', [], ['' => 'value']),
            'An environment variable name cannot be empty',
        ];
        yield 'an "=" in an environment variable name' => [
            static fn() => new ProcessCommand('php', [], ['TZ=UTC' => 'Europe/Skopje']),
            'cannot hold an "="',
        ];
        yield 'an environment value that is not a string' => [
            static fn() => new ProcessCommand('php', [], ['COUNT' => 3]),
            'named by strings and hold strings',
        ];
        yield 'no PHP binary' => [static fn() => new PhpCommand('run.php', [], ''), 'PHP binary cannot be empty'];
        yield 'options out of order' => [
            static fn() => new PhpCommand('run.php', [], null, [2 => '-n']),
            'arguments for PHP itself are an ordered list',
        ];
        yield 'no script' => [static fn() => new PhpCommand(''), 'The script to run cannot be empty'];
        yield 'NUL in the script' => [static fn() => new PhpCommand("run.php\0"), 'The script to run cannot be empty or hold a NUL byte'];
        yield 'script arguments out of order' => [
            static fn() => new PhpCommand('run.php', [1 => 'first', 5 => 'second']),
            'arguments of a script are an ordered list',
        ];
        yield 'a script argument that is not a string' => [
            static fn() => new PhpCommand('run.php', [17]),
            'Argument 0 is of type "int"',
        ];
        yield 'an option that reports the version' => [
            static fn() => new PhpCommand('run.php', [], null, ['-v']),
            '"-v" is not one of them',
        ];
        yield 'an option that checks the syntax' => [
            static fn() => new PhpCommand('run.php', [], null, ['-l']),
            '"-l" is not one of them',
        ];
        yield 'an option that runs other code' => [
            static fn() => new PhpCommand('run.php', [], null, ['-r', 'exit(0);']),
            '"-r" is not one of them',
        ];
        yield 'two options written as one' => [
            static fn() => new PhpCommand('run.php', [], null, ['-nv']),
            '"-nv" is not one of them',
        ];
        yield 'a long option that reports the version' => [
            static fn() => new PhpCommand('run.php', [], null, ['--version']),
            '"--version" is not one of them',
        ];
        yield 'an option left without its value' => [
            static fn() => new PhpCommand('run.php', [], null, ['-n', '-d']),
            '"-d" needs a value after it',
        ];
        yield 'no service' => [static fn() => CallableCommand::of(''), 'A service and a method are both needed'];
    }

    /**
     * @param callable(): mixed $build
     */
    #[DataProvider('refusedCommands')]
    public function testACommandRefusesWhatItCannotRun(callable $build, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);

        $build();
    }

    public function testAPhpCommandTakesTheOptionsThatSetUpTheRunOfTheScript(): void
    {
        $options = ['-n', '-d', 'memory_limit=1G', '-dmemory_limit=1G', '-c', '/etc/php', '-c/etc/php', '-z', 'ext.so', '--define', '-v'];

        $this->assertSame(
            [PHP_BINARY, ...$options, '-f', 'run.php', '--'],
            (new PhpCommand('run.php', [], null, $options))->resolve()->getCommandLine(),
        );
    }

    public function testTwoProgramsDifferingOnlyInAnArgumentAreTwoTasks(): void
    {
        $yesterday = RecurringTask::cron('@daily', new ProcessCommand('/usr/bin/report', ['--since=yesterday']));
        $lastWeek = RecurringTask::cron('@daily', new ProcessCommand('/usr/bin/report', ['--since=last-week']));

        $this->assertNotSame($yesterday->getId(), $lastWeek->getId());
    }

    public function testTheSameProgramDeclaredTwiceIsOneTask(): void
    {
        $this->assertSame(
            RecurringTask::cron('@daily', new ProcessCommand('/usr/bin/report', ['--now']))->getId(),
            RecurringTask::cron('@daily', new ProcessCommand('/usr/bin/report', ['--now']))->getId(),
        );
    }

    public function testAProgramAndAPhpScriptOfTheSameNameAreTwoTasks(): void
    {
        $this->assertNotSame(
            RecurringTask::cron('@daily', new ProcessCommand('report.php'))->getId(),
            RecurringTask::cron('@daily', new PhpCommand('report.php'))->getId(),
        );
    }

    public function testTwoCommandClassesDescribingThemselvesAlikeAreTwoTasks(): void
    {
        $this->assertSame((string) new CountingCommand(), (string) new OtherCountingCommand());
        $this->assertNotSame(
            RecurringTask::cron('@daily', new CountingCommand())->getId(),
            RecurringTask::cron('@daily', new OtherCountingCommand())->getId(),
        );
    }

    public function testACommandOfOneClassAndDescriptionIsOneTaskHoweverOftenItIsBuilt(): void
    {
        $this->assertSame(
            RecurringTask::cron('@daily', new CountingCommand())->getId(),
            RecurringTask::cron('@daily', new CountingCommand())->getId(),
        );
    }

    public function testAPhpCommandIsDescribedWithoutTheBinaryItInherits(): void
    {
        // The binary is the one of whichever process runs the command, so naming it here would
        // move the identifier of the task from one machine to the next.
        $this->assertStringNotContainsString(PHP_BINARY, (string) new PhpCommand('report.php'));
        $this->assertSame("php('report.php')", (string) new PhpCommand('report.php'));
    }

    public function testACommandSaysWhatItIsWithItsWholeDeclaration(): void
    {
        $command = new ProcessCommand('/usr/bin/report', ['--now'], ['TZ' => 'UTC'], '/srv/app');

        $this->assertSame("process('/usr/bin/report' '--now', environment('TZ'='UTC'), in '/srv/app')", (string) $command);
    }

    public function testACallableCommandSaysWhereItWasDeclared(): void
    {
        $line = __LINE__ + 1;
        $command = CallableCommand::call(static fn() => null);

        $this->assertSame(sprintf('callable(closure@%s:%d)', __FILE__, $line), (string) $command);
    }

    public function testACallableCommandSaysWhichServiceItCalls(): void
    {
        $this->assertSame('service(App\\Report::send)', (string) CallableCommand::of('App\\Report', 'send'));
    }

    public function testAHeldMethodAndAServiceOfTheSameNameAreTwoTasks(): void
    {
        // The first calls the object it holds, the second whatever the container answers with.
        $held = CallableCommand::call([new DateTimeImmutable(), 'getTimestamp']);
        $service = CallableCommand::of(DateTimeImmutable::class, 'getTimestamp');

        $this->assertSame('callable(DateTimeImmutable::getTimestamp)', (string) $held);
        $this->assertSame('service(DateTimeImmutable::getTimestamp)', (string) $service);
        $this->assertNotSame(
            RecurringTask::cron('@daily', $held)->getId(),
            RecurringTask::cron('@daily', $service)->getId(),
        );
    }

    public function testTheSameEnvironmentWrittenInAnotherOrderIsOneTask(): void
    {
        $this->assertSame(
            RecurringTask::cron('@daily', new ProcessCommand('/usr/bin/report', [], ['TZ' => 'UTC', 'LANG' => 'C']))->getId(),
            RecurringTask::cron('@daily', new ProcessCommand('/usr/bin/report', [], ['LANG' => 'C', 'TZ' => 'UTC']))->getId(),
        );
    }

    public function testTwoOptionListsThatReadAlikeAreStillTwoTasks(): void
    {
        $this->assertNotSame(
            (string) new PhpCommand('report.php', [], null, ['-d', 'memory_limit=1G']),
            (string) new PhpCommand('report.php', [], null, ['-d memory_limit=1G']),
        );
    }

    public function testAPhpCommandSaysItsOptionsAndItsEnvironmentEachInAFieldOfItsOwn(): void
    {
        $command = new PhpCommand('report.php', ['--now'], '/usr/bin/php', ['-d', 'memory_limit=1G'], ['TZ' => 'UTC', 'LANG' => 'C'], '/srv/app');

        $this->assertSame(
            "php('report.php' '--now', binary '/usr/bin/php', options('-d' 'memory_limit=1G'), environment('LANG'='C', 'TZ'='UTC'), in '/srv/app')",
            (string) $command,
        );
    }

    public function testAnEnvironmentVariableNamedLikeAnOptionIsNotThatOption(): void
    {
        $option = new PhpCommand('report.php', [], null, ['-dfoo'], ['A' => 'b']);
        $variable = new PhpCommand('report.php', [], null, [], ["option '-dfoo', A" => 'b']);

        $this->assertNotSame((string) $option, (string) $variable);
        $this->assertNotSame(
            RecurringTask::cron('@daily', $option)->getId(),
            RecurringTask::cron('@daily', $variable)->getId(),
        );
    }

    public function testTwoClosuresOfOneFileAreTwoTasks(): void
    {
        $first = CallableCommand::call(static fn() => null);
        $second = CallableCommand::call(static fn() => null);

        $this->assertNotSame((string) $first, (string) $second, 'the line they are written on tells them apart');
        $this->assertNotSame(
            RecurringTask::cron('@daily', $first)->getId(),
            RecurringTask::cron('@daily', $second)->getId(),
        );
    }
}
