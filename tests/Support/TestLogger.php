<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Support;

use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use RuntimeException;
use Stringable;

/**
 * Keeps the warnings, and fails at logging an error once told to, the way a log destination
 * that is gone does.
 */
final class TestLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $warnings = [];
    public bool $failing = false;

    public function log($level, string|Stringable $message, array $context = []): void
    {
        if ($this->failing && LogLevel::ERROR === $level) {
            throw new RuntimeException('The log destination is gone.');
        }

        if (LogLevel::WARNING === $level) {
            $this->warnings[] = (string) $message;
        }
    }
}
