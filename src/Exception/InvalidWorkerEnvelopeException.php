<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Exception;

use RuntimeException;

/**
 * What a worker was handed is not an envelope it can act on.
 */
final class InvalidWorkerEnvelopeException extends RuntimeException {}
