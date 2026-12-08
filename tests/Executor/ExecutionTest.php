<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Executor;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Yiisoft\Scheduler\Event\FailureEvent;
use Yiisoft\Scheduler\Handler\CommandTaskHandler;
use Yiisoft\Scheduler\RecurringTask;
use Yiisoft\Scheduler\Schedule;
use Yiisoft\Scheduler\Scheduler;
use Yiisoft\Scheduler\Tests\Support\TestClock;
use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\Exception\RuntimeException;
use Yiisoft\Scheduler\Executor\CallableCommand;
use Yiisoft\Scheduler\Executor\CallableExecutor;
use Yiisoft\Scheduler\Executor\ExecutorMap;
use Yiisoft\Scheduler\Executor\PhpCommand;
use Yiisoft\Scheduler\Executor\ProcessCommand;
use Yiisoft\Scheduler\TaskContext;
use Yiisoft\Scheduler\Tests\Support\StubContainer;
use Yiisoft\Scheduler\Trigger\CronExpressionTrigger;
use Yiisoft\Scheduler\Executor\CommandInterface;

use function array_map;
use function dirname;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function intval;
use function microtime;
use function mkdir;
use function pcntl_signal;
use function pcntl_signal_get_handler;
use function posix_kill;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function rmdir;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function usleep;

use const PHP_BINARY;
use const SIG_DFL;
use const SIGKILL;
use const SIGTERM;

/**
 * The three kinds this package ships, each doing the thing it stands for. None of them needs a
 * framework, a command registry or a message bus to do it.
 */
final class ExecutionTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $files = [];

    /**
     * @var list<string>
     */
    private array $directories = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        foreach ($this->directories as $directory) {
            foreach ((array) glob($directory . '/*') as $file) {
                @unlink((string) $file);
            }

            @rmdir($directory);
        }

        $this->files = [];
        $this->directories = [];

        parent::tearDown();
    }

    public function testACallableIsCalledWithTheContextOfTheRun(): void
    {
        $seen = null;
        $command = CallableCommand::call(static function (TaskContext $context) use (&$seen): string {
            $seen = $context->taskId;

            return 'done';
        });

        $this->assertSame('done', $this->execute($command));
        $this->assertSame('task', $seen);
    }

    public function testAServiceIsAskedOfTheContainerOfTheProcessRunningIt(): void
    {
        $service = new class {
            public int $ran = 0;

            public function send(): string
            {
                ++$this->ran;

                return 'sent';
            }
        };

        $executor = new CallableExecutor(new StubContainer(['report' => $service]));

        $this->assertSame('sent', $executor->execute(CallableCommand::of('report', 'send'), $this->context()));
        $this->assertSame(1, $service->ran);
    }

    public function testAServiceNeedsAContainerToBeAskedOf(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('needs the container of the process running it');

        (new CallableExecutor())->execute(CallableCommand::of('report', 'send'), $this->context());
    }

    public function testAServiceWithoutTheMethodSaysSo(): void
    {
        $executor = new CallableExecutor(new StubContainer(['report' => new DateTimeImmutable()]));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('has no callable "send" method');

        $executor->execute(CallableCommand::of('report', 'send'), $this->context());
    }

    public function testAProgramRunsInAProcessOfItsOwn(): void
    {
        $file = $this->file();

        $this->execute(new ProcessCommand(PHP_BINARY, ['-r', 'file_put_contents($argv[1], getmypid());', $file]));

        $this->assertNotSame('', file_get_contents($file));
        $this->assertNotSame((string) getmypid(), file_get_contents($file), 'the program is not this process');
    }

    public function testAnArgumentReachesTheProgramAsItWasWritten(): void
    {
        $file = $this->file();
        $literal = '$HOME; echo other > /dev/null && rm -rf *';

        $this->execute(new ProcessCommand(PHP_BINARY, ['-r', 'file_put_contents($argv[1], $argv[2]);', $file, $literal]));

        $this->assertSame($literal, file_get_contents($file), 'nothing read the argument as shell syntax');
    }

    public function testAProgramIsGivenTheEnvironmentItWasDeclaredWith(): void
    {
        $file = $this->file();
        $command = new ProcessCommand(
            PHP_BINARY,
            ['-r', 'file_put_contents($argv[1], (string) getenv("SCHEDULER_WINDOW"));', $file],
            ['SCHEDULER_WINDOW' => 'yesterday'],
        );

        $this->execute($command);

        $this->assertSame('yesterday', file_get_contents($file));
    }

    public function testAProgramThatFailsIsAFailedTask(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exited with code 3');

        $this->execute(new ProcessCommand(PHP_BINARY, ['-r', 'exit(3);']));
    }

    public function testAProgramThatIsNotThereIsAFailedTask(): void
    {
        // Whether the failure is the process never starting or the shell-less exec of it
        // exiting 127 is the operating system's business; either way the task failed.
        $this->expectException(RuntimeException::class);

        $this->execute(new ProcessCommand(__DIR__ . '/no-such-program'));
    }

    public function testAPhpScriptRunsUnderThePhpOfTheProcessThatStartsIt(): void
    {
        $output = $this->file();
        $script = $this->file();
        file_put_contents($script, '<?php file_put_contents($argv[1], PHP_BINARY . "|" . $argv[2]);');

        $this->execute(new PhpCommand($script, [$output, 'weekly']));

        $this->assertSame(PHP_BINARY . '|weekly', file_get_contents($output));
    }

    public function testAnOptionForPhpItselfIsInForceWhenTheScriptRuns(): void
    {
        $output = $this->file();
        $script = $this->file();
        file_put_contents($script, '<?php file_put_contents($argv[1], (string) ini_get("memory_limit"));');

        $this->execute(new PhpCommand($script, [$output], null, ['-d', 'memory_limit=123M']));

        $this->assertSame('123M', file_get_contents($output));
    }

    public function testAnEmptyArgumentReachesTheProgram(): void
    {
        $file = $this->file();

        $this->execute(new ProcessCommand(PHP_BINARY, ['-r', 'file_put_contents($argv[1], count($argv) . "|" . $argv[2]);', $file, '']));

        $this->assertSame('3|', file_get_contents($file), 'the empty argument is one argument, not none');
    }

    public function testAScriptNamedLikeAnOptionIsOpenedRatherThanRead(): void
    {
        $directory = $this->directory();
        $output = $this->file();
        file_put_contents($directory . '/-report.php', '<?php file_put_contents($argv[1], $argv[2]);');

        $this->execute(new PhpCommand('-report.php', [$output, 'ran'], null, [], [], $directory));

        $this->assertSame('ran', file_get_contents($output));
    }

    public function testAnArgumentNamedLikeAPhpOptionIsTheScriptsOwn(): void
    {
        $output = $this->file();
        $script = $this->file();
        file_put_contents($script, '<?php file_put_contents($argv[1], $argv[2]);');

        $this->execute(new PhpCommand($script, [$output, '--version']));

        $this->assertSame('--version', file_get_contents($output), 'PHP answered with the script rather than with itself');
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAProgramThatIgnoresTheRequestToStopDoesNotOutliveTheShutdown(): void
    {
        $file = $this->file();
        $clock = new TestClock();

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', new ProcessCommand(
                PHP_BINARY,
                ['-r', 'pcntl_signal(SIGTERM, SIG_IGN); file_put_contents($argv[1], (string) getmypid()); sleep(30);', $file],
            )),
        );

        $scheduler = new Scheduler([$schedule], new CommandTaskHandler(ExecutorMap::standard()), $clock);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);

        $deadline = microtime(true) + 10;
        while ('' === (string) file_get_contents($file) && microtime(true) < $deadline) {
            usleep(10_000);
        }

        $program = (int) file_get_contents($file);
        $this->assertGreaterThan(0, $program);

        // The loop is asked to stop before it starts, so all it does is shut its children down:
        // a request to stop, the time to honour it, and then the kill.
        $scheduler->stop();
        $scheduler->run(0.01);

        $deadline = microtime(true) + 5;
        while (posix_kill($program, 0) && microtime(true) < $deadline) {
            usleep(10_000);
        }

        $left = posix_kill($program, 0);

        if ($left) {
            posix_kill($program, SIGKILL);
        }

        $this->assertFalse($left, 'the program outlived the task process that was killed over it');
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testWhatAProgramStartedDoesNotOutliveTheShutdownOnceItsTaskProcessHasEnded(): void
    {
        $file = $this->file();
        $clock = new TestClock();
        $support = dirname(__DIR__) . '/Support';

        // The program ends of the SIGTERM and its task process with it, while the one the
        // program started ignores the signal and is all that is left of the process group.
        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', new ProcessCommand(
                PHP_BINARY,
                [$support . '/start-program.php', $support . '/ignore-termination.php', $file],
            )),
        );

        $scheduler = new Scheduler([$schedule], new CommandTaskHandler(ExecutorMap::standard()), $clock);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);

        $deadline = microtime(true) + 10;
        while ('' === (string) file_get_contents($file) && microtime(true) < $deadline) {
            usleep(10_000);
        }

        $started = (int) file_get_contents($file);
        $this->assertGreaterThan(0, $started);

        $scheduler->stop();
        $scheduler->run(0.01);

        $this->assertFalse($scheduler->hasRunningChildren());

        $deadline = microtime(true) + 5;
        while (posix_kill($started, 0) && microtime(true) < $deadline) {
            usleep(10_000);
        }

        $left = posix_kill($started, 0);

        if ($left) {
            posix_kill($started, SIGKILL);
        }

        $this->assertFalse($left, 'what the program started outlived the shutdown');
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAProgramIsStoppedWithTheTaskProcessThatStartedIt(): void
    {
        $file = $this->file();
        $clock = new TestClock();

        $schedule = (new Schedule())->task(
            RecurringTask::cron('* * * * *', new ProcessCommand(
                PHP_BINARY,
                ['-r', 'file_put_contents($argv[1], getmypid() . " " . posix_getppid()); sleep(30);', $file],
            )),
        );

        $dispatcher = new class implements EventDispatcherInterface {
            /** @var list<string> */
            public array $failures = [];

            public function dispatch(object $event): object
            {
                if ($event instanceof FailureEvent) {
                    $this->failures[] = $event->error->getMessage();
                    $event->ignore();
                }

                return $event;
            }
        };

        $scheduler = new Scheduler([$schedule], new CommandTaskHandler(ExecutorMap::standard()), $clock, $dispatcher);
        $scheduler->tick();
        $clock->advance('+1 minute');
        $scheduler->tick(true);

        $deadline = microtime(true) + 10;
        while ('' === (string) file_get_contents($file) && microtime(true) < $deadline) {
            usleep(10_000);
        }

        [$program, $taskProcess] = array_map(intval(...), explode(' ', (string) file_get_contents($file)) + [1 => '0']);
        $this->assertGreaterThan(0, $program);
        $this->assertGreaterThan(0, $taskProcess);

        // What a scheduler shutting down sends to each task process it forked.
        posix_kill($taskProcess, SIGTERM);

        $deadline = microtime(true) + 10;
        while ($scheduler->hasRunningChildren() && microtime(true) < $deadline) {
            $scheduler->reapChildren();
            usleep(10_000);
        }

        $left = posix_kill($program, 0);

        if ($left) {
            posix_kill($program, SIGKILL);
        }

        if ($scheduler->hasRunningChildren()) {
            posix_kill($taskProcess, SIGKILL);
            $this->fail('The task process ignored SIGTERM.');
        }

        $this->assertFalse($left, 'the program was left running behind its task process');
        $this->assertSame(
            [sprintf('The task process was terminated by signal %d.', SIGTERM)],
            $dispatcher->failures,
        );
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAProgramThatIgnoresTheRequestToStopIsKilledWhereNoSchedulerIsThereToKillIt(): void
    {
        $file = $this->file();
        $root = dirname(__DIR__, 2);
        $null = ['file', '/dev/null', 'r+'];

        // A process of its own calling the executor, as a tick run from cron does: a SIGTERM
        // ends it, and no scheduler above it kills what it leaves waiting.
        $caller = proc_open(
            [
                PHP_BINARY,
                $root . '/tests/Support/execute-program.php',
                $root . '/vendor/autoload.php',
                $root . '/tests/Support/ignore-termination.php',
                $file,
            ],
            [$null, $null, $null],
            $pipes,
        );
        $this->assertIsResource($caller);

        $deadline = microtime(true) + 10;
        while ('' === (string) file_get_contents($file) && microtime(true) < $deadline) {
            usleep(10_000);
        }

        $program = (int) file_get_contents($file);
        $this->assertGreaterThan(0, $program);

        proc_terminate($caller, SIGTERM);

        // The five seconds the program is given, and as many again for the caller to end.
        $deadline = microtime(true) + 10;
        do {
            $status = proc_get_status($caller);
            usleep(10_000);
        } while ($status['running'] && microtime(true) < $deadline);

        $deadline = microtime(true) + 5;
        while (posix_kill($program, 0) && microtime(true) < $deadline) {
            usleep(10_000);
        }

        $left = posix_kill($program, 0);

        if ($left) {
            posix_kill($program, SIGKILL);
        }

        if ($status['running']) {
            proc_terminate($caller, SIGKILL);
        }

        proc_close($caller);

        $this->assertFalse($status['running'], 'the caller was left waiting for a program that does not stop');
        $this->assertTrue($status['signaled'], 'the caller ends the way it was asked to');
        $this->assertSame(SIGTERM, $status['termsig']);
        $this->assertFalse($left, 'the program outlived the caller that was asked to stop');
    }

    #[RequiresPhpExtension('pcntl')]
    public function testAProcessHandlingTheSignalItselfKeepsItsHandler(): void
    {
        $file = $this->file();
        $handler = static function (): void {};
        pcntl_signal(SIGTERM, $handler);

        try {
            $this->execute(new ProcessCommand(PHP_BINARY, ['-r', 'file_put_contents($argv[1], "ran");', $file]));

            $this->assertSame('ran', file_get_contents($file));
            $this->assertSame($handler, pcntl_signal_get_handler(SIGTERM));
        } finally {
            pcntl_signal(SIGTERM, SIG_DFL);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAProgramEndedByASignalIsAFailedTask(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf('program was terminated by signal %d', SIGKILL));

        $this->execute(new ProcessCommand(PHP_BINARY, ['-r', 'posix_kill(getmypid(), SIGKILL);']));
    }

    private function execute(object $command): mixed
    {
        /** @var CommandInterface $command */
        return ExecutorMap::standard()->for($command)->execute($command, $this->context());
    }

    private function directory(): string
    {
        $directory = (string) tempnam(sys_get_temp_dir(), 'scheduler-test-');
        unlink($directory);
        mkdir($directory);
        $this->directories[] = $directory;

        return $directory;
    }

    private function file(): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'scheduler-test-');
        $this->files[] = $file;

        return $file;
    }

    private function context(): TaskContext
    {
        return new TaskContext('default', 'task', new CronExpressionTrigger('* * * * *'), new DateTimeImmutable(), null);
    }
}
