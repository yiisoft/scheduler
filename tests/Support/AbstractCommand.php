<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Support;

use Yiisoft\Scheduler\Executor\CommandInterface;

/**
 * A command class no command can be of.
 */
abstract class AbstractCommand implements CommandInterface {}
