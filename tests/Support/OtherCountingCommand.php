<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Support;

use Yiisoft\Scheduler\Executor\CommandInterface;

/**
 * A command of another class describing itself the way {@see CountingCommand} does.
 */
final class OtherCountingCommand implements CommandInterface
{
    public function __toString(): string
    {
        return 'counting()';
    }
}
