<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Support;

use Yiisoft\Scheduler\Lock\LockInterface;

/**
 * A lock that says whether it is held and how many times it has been taken, for a test about
 * what is done inside one hold of it.
 */
final class CountingLock implements LockInterface
{
    private bool $held = false;
    private int $acquisitions = 0;

    public function acquire(int $timeout = 0): bool
    {
        if ($this->held) {
            return false;
        }

        ++$this->acquisitions;

        return $this->held = true;
    }

    public function release(): void
    {
        $this->held = false;
    }

    public function isHeld(): bool
    {
        return $this->held;
    }

    public function acquisitions(): int
    {
        return $this->acquisitions;
    }
}
