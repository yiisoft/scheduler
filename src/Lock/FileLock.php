<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Lock;

use Yiisoft\Scheduler\Exception\RuntimeException;

use function fclose;
use function flock;
use function fopen;
use function hrtime;
use function sprintf;
use function sys_get_temp_dir;
use function usleep;

use const DIRECTORY_SEPARATOR;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;

/**
 * A schedule lock held on a file, for the processes of one host.
 *
 * ```php
 * $schedule->lock(new FileLock('/var/run/app/schedule.lock'));
 * ```
 *
 * The lock is the operating system's, so it is let go when the process holding it ends,
 * however it ends. It keeps apart the processes that open the same file and nobody else: it is
 * not a lock between servers, and two processes that are given different paths, or the same
 * path in two different filesystems, do not see each other.
 *
 * A schedule with a state and no lock of its own is given one of these, see
 * {@see inTemporaryDirectory()}.
 */
final class FileLock implements LockInterface
{
    /** How long to wait between two attempts at a lock that is being waited for. */
    private const RETRY_MICROSECONDS = 10_000;

    /** @var resource|null The open file, while the lock is held. */
    private $handle = null;

    public function __construct(
        private readonly string $path,
    ) {}

    /**
     * A lock on a file of the given name in the temporary directory of the system.
     *
     * Every process that reads the same temporary directory and asks for the same name gets the
     * same lock, whichever application it belongs to. Processes that are given temporary
     * directories of their own, as a systemd unit with `PrivateTmp=` is, do not.
     */
    public static function inTemporaryDirectory(string $name): self
    {
        return new self(sys_get_temp_dir() . DIRECTORY_SEPARATOR . $name . '.lock');
    }

    public function acquire(int $timeout = 0): bool
    {
        if (null !== $this->handle) {
            return false;
        }

        // Created where it is missing. Where it is there and not this user's to write, reading
        // it is enough to lock it.
        $handle = @fopen($this->path, 'c') ?: @fopen($this->path, 'r');

        // A lock that cannot be asked for is not a lock that is free: saying so would let two
        // processes through at once.
        if (false === $handle) {
            throw new RuntimeException(sprintf('Unable to open the lock file "%s".', $this->path));
        }

        $deadline = hrtime(true) + $timeout * 1_000_000_000;

        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (hrtime(true) >= $deadline) {
                fclose($handle);

                return false;
            }

            usleep(self::RETRY_MICROSECONDS);
        }

        $this->handle = $handle;

        return true;
    }

    public function release(): void
    {
        if (null === $this->handle) {
            return;
        }

        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }
}
