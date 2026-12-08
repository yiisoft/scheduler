<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Executor;

use Closure;
use ReflectionFunction;
use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\RecurringTask;

use function is_array;
use function is_object;
use function is_string;
use function sprintf;

/**
 * Application code to call.
 *
 * Given a callable, the command holds that callable and the process holding the command is the
 * one that calls it. Given the name of a service and a method, it holds the two names, and the
 * process that runs it asks its container for the service: the dependencies are then the ones
 * of the process doing the work rather than the ones of the process that planned it.
 *
 * The two describe themselves differently, `callable(...)` and `service(...)`: one calls the
 * object it was given and the other whatever the container answers with, which are two tasks
 * even where the class and the method are the same.
 */
final class CallableCommand implements CommandInterface
{
    /**
     * @param array{string, string}|null $service The service and method to ask a container for.
     */
    private function __construct(
        private readonly ?Closure $callable,
        private readonly ?array $service,
        private readonly string $description,
    ) {}

    public function __toString(): string
    {
        return $this->description;
    }

    /**
     * A callable this process already holds.
     *
     * It is described by where it is declared: the file and line of a closure, the class and
     * method of anything else. What a closure captured and what the object of a method holds
     * are not part of that, so two callables of one declaration differing only in those are
     * one task to a checkpoint. Give each a stable identifier of its own with
     * {@see RecurringTask::withId()}.
     */
    public static function call(callable $callable): self
    {
        return new self(Closure::fromCallable($callable), null, sprintf('callable(%s)', self::describe($callable)));
    }

    /**
     * A method of a service, resolved by the container of whichever process runs the command.
     *
     * It is described as a service rather than as a callable, so it is never taken for a
     * callable holding an object of a class of the same name.
     *
     * @param string $service The container entry, usually a class name.
     * @param string $method The method to call on it.
     */
    public static function of(string $service, string $method = '__invoke'): self
    {
        if ('' === $service || '' === $method) {
            throw new LogicException('A service and a method are both needed to name a callable.');
        }

        return new self(null, [$service, $method], sprintf('service(%s::%s)', $service, $method));
    }

    /**
     * The callable this command holds, or null when it names a service instead.
     */
    public function getCallable(): ?Closure
    {
        return $this->callable;
    }

    /**
     * The service and method to ask a container for, or null when the command holds a callable.
     *
     * @return array{string, string}|null
     */
    public function getService(): ?array
    {
        return $this->service;
    }

    private static function describe(callable $callable): string
    {
        if ($callable instanceof Closure) {
            $reflection = new ReflectionFunction($callable);

            return sprintf('closure@%s:%d', $reflection->getFileName() ?: 'unknown', $reflection->getStartLine());
        }

        if (is_string($callable)) {
            return $callable;
        }

        if (is_object($callable)) {
            return sprintf('%s::__invoke', $callable::class);
        }

        // The same way a task given as an array is described, so that the two forms of writing
        // down one method read alike.
        if (is_array($callable)) {
            $target = $callable[0];

            return sprintf('%s::%s', is_object($target) ? $target::class : $target, $callable[1]);
        }

        return 'unknown';
    }
}
