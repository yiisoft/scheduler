<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Lock;

use PHPUnit\Framework\TestCase;
use Yiisoft\Scheduler\Exception\RuntimeException;
use Yiisoft\Scheduler\Lock\FileLock;

use function bin2hex;
use function function_exists;
use function hrtime;
use function is_file;
use function random_bytes;
use function sys_get_temp_dir;
use function unlink;
use function usleep;

use const DIRECTORY_SEPARATOR;

final class FileLockTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'yii_scheduler_test_' . bin2hex(random_bytes(8)) . '.lock';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function testTheLockIsHeldByOneHolderAtATime(): void
    {
        $lock = new FileLock($this->path);
        $other = new FileLock($this->path);

        $this->assertTrue($lock->acquire());
        $this->assertFalse($lock->acquire(), 'a lock already held is not free, to its holder either');
        $this->assertFalse($other->acquire());

        $lock->release();

        $this->assertTrue($other->acquire());

        $other->release();
    }

    public function testReleasingALockThatIsNotHeldDoesNothing(): void
    {
        $lock = new FileLock($this->path);
        $other = new FileLock($this->path);

        $this->assertTrue($other->acquire());

        $lock->release();

        $this->assertFalse($lock->acquire(), 'the lock of the other holder was left alone');

        $other->release();
    }

    public function testALockHeldByAnotherProcessIsNotFree(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('Another process to hold the lock needs ext-pcntl.');
        }

        $lock = new FileLock($this->path);
        $this->assertTrue($lock->acquire());

        $pid = pcntl_fork();

        if (0 === $pid) {
            // The child asks through a lock of its own: the one it inherited is the parent's.
            exit((new FileLock($this->path))->acquire() ? 1 : 0);
        }

        if (-1 === $pid) {
            $this->markTestSkipped('This build of PHP cannot fork.');
        }

        pcntl_waitpid($pid, $status);
        $lock->release();

        $this->assertSame(0, pcntl_wexitstatus($status));
    }

    public function testATimeoutWaitsForTheLock(): void
    {
        $lock = new FileLock($this->path);
        $other = new FileLock($this->path);

        $this->assertTrue($other->acquire());

        $started = hrtime(true);

        $this->assertFalse($lock->acquire(1));
        $this->assertGreaterThanOrEqual(1.0, (hrtime(true) - $started) / 1_000_000_000);

        $other->release();
    }

    public function testALockWaitedForIsTakenOnceItIsFree(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('Another process to hold the lock needs ext-pcntl.');
        }

        $pid = pcntl_fork();

        if (0 === $pid) {
            $held = new FileLock($this->path);
            $held->acquire();
            usleep(300_000);
            $held->release();

            exit(0);
        }

        if (-1 === $pid) {
            $this->markTestSkipped('This build of PHP cannot fork.');
        }

        // Long enough for the child to have taken it.
        usleep(100_000);

        $lock = new FileLock($this->path);

        $this->assertTrue($lock->acquire(5));

        $lock->release();
        pcntl_waitpid($pid, $status);
    }

    /**
     * A lock that cannot be asked for is not a lock that is free.
     */
    public function testALockFileThatCannotBeOpenedIsAnError(): void
    {
        $lock = new FileLock($this->path . DIRECTORY_SEPARATOR . 'missing' . DIRECTORY_SEPARATOR . 'schedule.lock');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to open the lock file');

        $lock->acquire();
    }

    public function testALockOfOneNameInTheTemporaryDirectoryIsOneLock(): void
    {
        $name = 'yii_scheduler_test_' . bin2hex(random_bytes(8));
        $this->path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $name . '.lock';

        $lock = FileLock::inTemporaryDirectory($name);

        $this->assertTrue($lock->acquire());
        $this->assertFalse(FileLock::inTemporaryDirectory($name)->acquire());
        $this->assertFileExists($this->path);

        $lock->release();
    }
}
