<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler;

use Psr\SimpleCache\CacheInterface;
use DateInterval;
use DateTimeImmutable;
use Yiisoft\Scheduler\Lock\LockInterface;
use Yiisoft\Scheduler\Lock\MutexLock;
use Throwable;

use function array_key_exists;
use function is_int;
use function max;
use function array_values;
use function sprintf;

/**
 * A named collection of recurring tasks plus the runtime options applying to them as a whole.
 */
final class Schedule
{
    /** @var array<string, RecurringTask> */
    private array $tasks = [];
    private ?LockInterface $lock = null;
    private ?CacheInterface $state = null;
    private bool $onlyLastMissedRun = false;
    private ?DateInterval $reclaimAfter = null;
    private ?DateInterval $replaceOwnerAfter = null;
    private ?string $revision = null;
    /** @var list<callable(TaskContext, RecurringTask): void> */
    private array $beforeListeners = [];
    /** @var list<callable(TaskContext, RecurringTask, mixed): void> */
    private array $afterListeners = [];
    /** @var list<callable(TaskContext, RecurringTask, Throwable): void> */
    private array $failureListeners = [];

    public function __construct(
        private readonly string $name = 'default',
    ) {}

    /**
     * Adds a task to the schedule.
     */
    public function task(RecurringTask $task, RecurringTask ...$tasks): static
    {
        foreach ([$task, ...$tasks] as $item) {
            $id = $item->getId();

            if (array_key_exists($id, $this->tasks)) {
                throw new Exception\LogicException(sprintf(
                    'A task with id "%s" already exists in the schedule. Tasks sharing a trigger and a target need'
                    . ' identifiers of their own, see RecurringTask::withId().',
                    $id,
                ));
            }

            $this->tasks[$id] = $item;
        }

        return $this;
    }

    /**
     * @return list<RecurringTask>
     */
    public function tasks(): array
    {
        return array_values($this->tasks);
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Prevents overlapping runs of this schedule across processes; the first process
     * acquiring the lock runs the tasks, the others skip the tick silently.
     *
     * {@see MutexLock} wraps a yiisoft/mutex implementation; anything else that can be held by
     * one process at a time implements {@see LockInterface} itself.
     */
    public function lock(LockInterface $lock): static
    {
        $this->lock = $lock;

        return $this;
    }

    /**
     * Persists the schedule checkpoint, so a restarted process catches up the runs it missed.
     */
    public function stateful(CacheInterface $cache): static
    {
        $this->state = $cache;

        return $this;
    }

    /**
     * Sets how long a claimed run is left to its process before the schedule takes it back.
     * Every claim is taken back once the window runs out, including one whose process is still
     * there; a gone process of this host is noticed before that with ext-posix.
     *
     * It has to outlast the work itself. The window starts when the run starts rather than when
     * it was claimed, so the wait for a free slot under `--max-processes` is not charged against
     * it. Taking a run back while its process still means to make it runs the task twice.
     *
     * @param DateInterval|int $after The window, as a date interval or a number of seconds.
     */
    public function reclaimAfter(DateInterval|int $after): static
    {
        if (is_int($after)) {
            $after = new DateInterval(sprintf('PT%dS', max(0, $after)));
        }

        // A window of nothing would make every claim abandoned the moment it is read back, which
        // is the double run it is there to prevent.
        $epoch = new DateTimeImmutable('@0');

        if ($epoch->add($after) <= $epoch) {
            throw new Exception\LogicException('The reclaim window must be greater than zero.');
        }

        $this->reclaimAfter = $after;

        return $this;
    }

    public function getReclaimAfter(): DateInterval
    {
        return $this->reclaimAfter ??= new DateInterval('P1D');
    }

    /**
     * Sets how long a process planning this schedule is left after it was last heard from
     * before another process may take the schedule over.
     *
     * One process plans a schedule at a time. A process that stops hands it back, one that is
     * killed on this host is noticed as soon as the next process looks, and one that is still
     * there on this host is never replaced. This window only bounds the case none of those
     * covers: an owner on another host, or on a host without ext-posix, which cannot be asked
     * about. It has to outlast the longest a tick of this schedule can take, because a planner
     * still working its way through a tick has not been heard from either, and replacing it is
     * two processes planning one schedule.
     *
     * @param DateInterval|int $after The window, as a date interval or a number of seconds.
     */
    public function replaceOwnerAfter(DateInterval|int $after): static
    {
        if (is_int($after)) {
            $after = new DateInterval(sprintf('PT%dS', max(0, $after)));
        }

        // A window of nothing would hand the schedule to whichever process looked last, which
        // is the second planner it exists to prevent.
        $epoch = new DateTimeImmutable('@0');

        if ($epoch->add($after) <= $epoch) {
            throw new Exception\LogicException('The owner replacement window must be greater than zero.');
        }

        $this->replaceOwnerAfter = $after;

        return $this;
    }

    public function getReplaceOwnerAfter(): DateInterval
    {
        return $this->replaceOwnerAfter ??= new DateInterval('P1D');
    }

    /**
     * Names the revision of the application this schedule was built from: a release, a commit,
     * the hash of a configuration file.
     *
     * A process plans a schedule under one revision, and is fenced once the record of the
     * schedule holds another. Left unset, the revision is worked out from the tasks, as their
     * identifiers together with the trigger and the task to run of each, and from
     * {@see processOnlyLastMissedRun()}, {@see reclaimAfter()} and {@see replaceOwnerAfter()}.
     * That cannot see what is behind a task: the body of a closure, the code of a command.
     * Set, it stands for all of it and nothing is worked out.
     */
    public function revision(string $revision): static
    {
        if ('' === $revision) {
            throw new Exception\LogicException('The schedule revision must not be empty.');
        }

        $this->revision = $revision;

        return $this;
    }

    public function getRevision(): ?string
    {
        return $this->revision;
    }

    /**
     * Whether the schedule checkpoint is persisted.
     *
     * Only a stateful schedule can be driven by a command that exits between runs, such as a
     * `schedule:run` cron entry: without a checkpoint a new process cannot tell what already ran.
     */
    public function isStateful(): bool
    {
        return null !== $this->state;
    }

    /**
     * When the process was down and several runs were missed, runs only the latest one.
     */
    public function processOnlyLastMissedRun(bool $onlyLast = true): static
    {
        $this->onlyLastMissedRun = $onlyLast;

        return $this;
    }

    /**
     * @param callable(TaskContext, RecurringTask): void $listener
     */
    public function before(callable $listener): static
    {
        $this->beforeListeners[] = $listener;

        return $this;
    }

    /**
     * @param callable(TaskContext, RecurringTask, mixed): void $listener
     */
    public function after(callable $listener): static
    {
        $this->afterListeners[] = $listener;

        return $this;
    }

    /**
     * @param callable(TaskContext, RecurringTask, Throwable): void $listener
     */
    public function onFailure(callable $listener): static
    {
        $this->failureListeners[] = $listener;

        return $this;
    }

    /**
     * @internal
     */
    public function getLock(): ?LockInterface
    {
        return $this->lock;
    }

    /**
     * @internal
     */
    public function getState(): ?CacheInterface
    {
        return $this->state;
    }

    /**
     * @internal
     */
    public function shouldProcessOnlyLastMissedRun(): bool
    {
        return $this->onlyLastMissedRun;
    }

    /**
     * @internal
     *
     * @return list<callable(TaskContext, RecurringTask): void>
     */
    public function getBeforeListeners(): array
    {
        return $this->beforeListeners;
    }

    /**
     * @internal
     *
     * @return list<callable(TaskContext, RecurringTask, mixed): void>
     */
    public function getAfterListeners(): array
    {
        return $this->afterListeners;
    }

    /**
     * @internal
     *
     * @return list<callable(TaskContext, RecurringTask, Throwable): void>
     */
    public function getFailureListeners(): array
    {
        return $this->failureListeners;
    }
}
