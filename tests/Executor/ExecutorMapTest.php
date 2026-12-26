<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Executor;

use PHPUnit\Framework\TestCase;
use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\Executor\CallableCommand;
use Yiisoft\Scheduler\Executor\CallableExecutor;
use Yiisoft\Scheduler\Executor\CommandInterface;
use Yiisoft\Scheduler\Executor\ExecutorMap;
use Yiisoft\Scheduler\Executor\PhpCommand;
use Yiisoft\Scheduler\Executor\PhpExecutor;
use Yiisoft\Scheduler\Executor\ProcessCommand;
use Yiisoft\Scheduler\Executor\ProcessExecutor;
use Yiisoft\Scheduler\TaskContext;
use Yiisoft\Scheduler\Tests\Support\AbstractCommand;
use Yiisoft\Scheduler\Tests\Support\CountingCommand;
use Yiisoft\Scheduler\Tests\Support\CountingExecutor;
use Yiisoft\Scheduler\Tests\Support\SpecialCountingCommand;
use Yiisoft\Scheduler\Trigger\CronExpressionTrigger;
use DateTimeImmutable;

use function array_keys;
use function class_alias;
use function class_exists;
use function strtolower;
use function strtoupper;

/**
 * Which executor a command goes to, and what happens to one that goes nowhere.
 */
final class ExecutorMapTest extends TestCase
{
    public function testACommandGoesToTheExecutorRegisteredForItsClass(): void
    {
        $map = ExecutorMap::standard();

        $this->assertInstanceOf(CallableExecutor::class, $map->for(CallableCommand::call(static fn() => null)));
        $this->assertInstanceOf(ProcessExecutor::class, $map->for(new ProcessCommand('php')));
        $this->assertInstanceOf(PhpExecutor::class, $map->for(new PhpCommand('run.php')));
    }

    public function testACommandClassNobodyRegisteredIsAnErrorRatherThanAGuess(): void
    {
        $map = new ExecutorMap([ProcessCommand::class => new ProcessExecutor()]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('No executor is registered for "' . PhpCommand::class . '". Registered: ' . ProcessCommand::class);

        $map->for(new PhpCommand('run.php'));
    }

    public function testAnEmptyMapSaysSoRatherThanListingNothing(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Registered: nothing.');

        (new ExecutorMap())->for(new ProcessCommand('php'));
    }

    public function testASubclassIsACommandOfItsOwn(): void
    {
        $executor = $this->counting();
        $map = new ExecutorMap([CountingCommand::class => $executor]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('No executor is registered for "' . SpecialCountingCommand::class . '"');

        $map->for(new SpecialCountingCommand());
    }

    public function testACommandKindOfTheApplicationsOwnIsRunByItsOwnExecutor(): void
    {
        $executor = $this->counting();
        $map = ExecutorMap::standard()->with([CountingCommand::class => $executor]);

        $map->for(new CountingCommand())->execute(new CountingCommand(), $this->context());

        $this->assertSame(1, $executor->ran);
        $this->assertInstanceOf(ProcessExecutor::class, $map->for(new ProcessCommand('php')));
    }

    public function testARegistrationReplacesTheOneItShares(): void
    {
        $executor = $this->counting();
        $map = ExecutorMap::standard()->with([ProcessCommand::class => $executor]);

        $this->assertSame($executor, $map->for(new ProcessCommand('php')));
    }

    public function testAClassRegisteredUnderAnotherSpellingOfItsNameIsStillFound(): void
    {
        $executor = $this->counting();
        // Made first: a name in another case finds a class PHP already has, and is not
        // something to load one by where file names are told apart by case.
        $command = new CountingCommand();

        $this->assertSame(
            $executor,
            (new ExecutorMap([strtolower(CountingCommand::class) => $executor]))->for($command),
        );
        $this->assertSame(
            [CountingCommand::class],
            array_keys((new ExecutorMap([strtolower(CountingCommand::class) => $executor]))->all()),
        );
    }

    public function testAClassRegisteredUnderAnAliasIsStillFound(): void
    {
        $alias = CountingCommand::class . 'Alias';

        if (!class_exists($alias, false)) {
            class_alias(CountingCommand::class, $alias);
        }

        $executor = $this->counting();

        $this->assertSame($executor, (new ExecutorMap([$alias => $executor]))->for(new CountingCommand()));
    }

    public function testARegistrationUnderAnotherSpellingReplacesTheOneItShares(): void
    {
        $executor = $this->counting();
        $map = ExecutorMap::standard()->with([strtoupper(ProcessCommand::class) => $executor]);

        $this->assertSame($executor, $map->for(new ProcessCommand('php')));
        $this->assertCount(3, $map->all());
    }

    public function testOneClassRegisteredUnderTwoNamesIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            '"' . strtolower(CountingCommand::class) . '" names "' . CountingCommand::class . '", which already has an executor',
        );

        new ExecutorMap([
            CountingCommand::class => $this->counting(),
            strtolower(CountingCommand::class) => $this->counting(),
        ]);
    }

    public function testOnlyACommandClassCanBeRegistered(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('does not implement "' . CommandInterface::class . '"');

        /** @psalm-suppress InvalidArgument */
        new ExecutorMap([DateTimeImmutable::class => $this->counting()]);
    }

    public function testAnAbstractClassIsNotAClassCommandsAreOf(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('is not a class commands are of');

        new ExecutorMap([AbstractCommand::class => $this->counting()]);
    }

    private function counting(): CountingExecutor
    {
        return new CountingExecutor();
    }

    private function context(): TaskContext
    {
        return new TaskContext('default', 'task', new CronExpressionTrigger('* * * * *'), new DateTimeImmutable(), null);
    }
}
