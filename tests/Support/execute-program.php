<?php

declare(strict_types=1);

/**
 * Runs a PHP script through the executor of programs from a process nothing manages: not one
 * the scheduler forked, and one a SIGTERM ends.
 *
 * @var list<string> $argv The autoloader to use, the script to run, then its arguments.
 */

use Yiisoft\Scheduler\Executor\ProcessCommand;
use Yiisoft\Scheduler\Executor\ProcessExecutor;
use Yiisoft\Scheduler\TaskContext;
use Yiisoft\Scheduler\Trigger\CronExpressionTrigger;

require $argv[1];

(new ProcessExecutor())->execute(
    new ProcessCommand(\PHP_BINARY, \array_slice($argv, 2)),
    new TaskContext('default', 'task', new CronExpressionTrigger('* * * * *'), new DateTimeImmutable(), null),
);
