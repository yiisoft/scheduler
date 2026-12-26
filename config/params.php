<?php

declare(strict_types=1);

use Yiisoft\Scheduler\Command\ListCommand;
use Yiisoft\Scheduler\Command\RunCommand;
use Yiisoft\Scheduler\Command\WorkCommand;
use Yiisoft\Scheduler\Command\WorkerCommand;

return [
    'yiisoft/yii-console' => [
        'commands' => [
            'schedule:run' => RunCommand::class,
            'schedule:work' => WorkCommand::class,
            'schedule:list' => ListCommand::class,
            'schedule:worker' => WorkerCommand::class,
        ],
    ],
    'yiisoft/scheduler' => [
        'tasks' => [],
        // e.g. ['/usr/bin/php', '/app/yii', 'schedule:worker']; null runs tasks one after another.
        'workerCommand' => null,
        // e.g. a release tag or a commit; null works the revision out from the tasks, and runs
        // tasks one after another.
        'revision' => null,
    ],
];
