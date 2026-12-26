<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Support;

/**
 * A subclass of a command class, which nothing is registered for by itself.
 */
final class SpecialCountingCommand extends CountingCommand
{
    public function __toString(): string
    {
        return 'counting(special)';
    }
}
