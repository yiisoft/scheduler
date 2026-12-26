<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Support;

use Yiisoft\Scheduler\Executor\CommandInterface;

/**
 * A command kind of an application's own, run by {@see CountingExecutor}.
 */
class CountingCommand implements CommandInterface
{
    public function __toString(): string
    {
        return 'counting()';
    }
}
