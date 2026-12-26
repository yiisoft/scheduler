<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler;

/**
 * What the scheduler calls in place of the real function once this file is loaded: a fork the
 * system refuses. Loaded only by tests that run in a process of their own, as it cannot be
 * taken back.
 */
function pcntl_fork(): int
{
    return -1;
}
