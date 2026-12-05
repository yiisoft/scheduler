<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Exception;

use RuntimeException;

/**
 * A worker process could not be started at all, so nothing of its task can have run.
 */
final class WorkerLaunchException extends RuntimeException {}
