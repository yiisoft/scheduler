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
        // The command schedule:work starts a worker with, e.g.
        // ['/usr/bin/php', '/app/yii', 'schedule:worker']. Without one, and without a ledger
        // registered in the container, due tasks run one after another in schedule:work itself.
        'workerCommand' => null,
    ],
];
