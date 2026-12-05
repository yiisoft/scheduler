<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Exception;

use RuntimeException;

/**
 * What a worker was handed is not an envelope it can act on.
 *
 * Thrown before anything of the application is built, so that malformed or oversized input
 * never gets as far as the ledger, let alone a task.
 */
final class InvalidWorkerEnvelopeException extends RuntimeException {}
