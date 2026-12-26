<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Support;

use Psr\Container\ContainerInterface;

/**
 * A container that keeps what it was asked for, in the order it was asked.
 */
final class RecordingContainer implements ContainerInterface
{
    /** @var list<string> */
    public array $asked = [];

    public function __construct(private readonly ContainerInterface $container) {}

    public function get(string $id): mixed
    {
        $this->asked[] = $id;

        return $this->container->get($id);
    }

    public function has(string $id): bool
    {
        return $this->container->has($id);
    }
}
