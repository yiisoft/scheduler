<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Ledger;

use Yiisoft\Scheduler\Exception\LogicException;

use function sprintf;
use function strlen;

/**
 * Enough of a started process to recognise it again after a restart, and no more.
 *
 * Bounded on purpose. A durable record is read by a process that did not write it, possibly on
 * another host and under another deployment, so what goes in has to be small, scalar and free
 * of anything an application would mind seeing in a database: no command line, no environment,
 * no arguments.
 *
 * None of these fields prove ownership on their own. A pid is reused, a host name is shared by
 * containers, and a start time is only meaningful beside the boot it was taken in. Together
 * they let an observer say "this is not the process I launched" with confidence, which is the
 * question recovery actually asks.
 */
final class LaunchDescription
{
    private const MAX_LENGTH = 255;

    public function __construct(
        public readonly string $host,
        public readonly int $pid,
        /** Identifies the boot the pid was taken in, where the platform offers one. */
        public readonly ?string $bootId = null,
        /** The process start time as the platform reports it, which tells a reused pid apart. */
        public readonly ?string $startedAt = null,
        /**
         * Which attempt at the execution launched the process. Written by the ledger as the
         * launch is recorded, whatever the caller gave, and kept with the process when the
         * execution is given to another attempt. An attempt launches once, so this names one
         * launch where every other fact here may be shared by two: a host hands a pid out
         * again, and the boot and the start time are there only where the platform offers them.
         *
         * @var positive-int|null
         */
        public readonly ?int $attempt = null,
    ) {
        if ($pid <= 0) {
            throw new LogicException('The pid of a launch must be greater than zero.');
        }

        foreach (['host' => $host, 'bootId' => $bootId, 'startedAt' => $startedAt] as $name => $value) {
            if (null !== $value && strlen($value) > self::MAX_LENGTH) {
                throw new LogicException(sprintf(
                    'The %s of a launch must be at most %d characters.',
                    $name,
                    self::MAX_LENGTH,
                ));
            }
        }
    }

    /**
     * Whether what was observed cannot be the process that was recorded.
     *
     * The only question these facts answer. Two descriptions agreeing proves nothing: a pid is
     * handed to something else once its process is gone, and a host and a pid that match with
     * neither a boot id nor a start time to tell them apart are exactly the case a reused pid
     * looks like. One recorded fact differing is proof the other way, which is the answer
     * recovery can act on, and a fact that only one side has is not a difference.
     */
    public function contradicts(self $other): bool
    {
        return $this->host !== $other->host
            || $this->pid !== $other->pid
            || self::differ($this->bootId, $other->bootId)
            || self::differ($this->startedAt, $other->startedAt);
    }

    /**
     * The same description, as of a process launched by the given attempt.
     *
     * @param positive-int $attempt
     */
    public function launchedBy(int $attempt): self
    {
        return new self($this->host, $this->pid, $this->bootId, $this->startedAt, $attempt);
    }

    /**
     * Whether this is the other description, fact for fact, the launching attempt included.
     *
     * What a release is held to: the caller names the process it is giving up as the record
     * described it, and a record that has since come to hold another one is left alone. The
     * attempt is what tells the two apart when a later launch on the same host was handed the
     * pid of the earlier one, so a description without one names no launch and matches none.
     */
    public function equals(self $other): bool
    {
        return null !== $this->attempt
            && $this->attempt === $other->attempt
            && $this->host === $other->host
            && $this->pid === $other->pid
            && $this->bootId === $other->bootId
            && $this->startedAt === $other->startedAt;
    }

    private static function differ(?string $recorded, ?string $observed): bool
    {
        return null !== $recorded && null !== $observed && $recorded !== $observed;
    }
}
