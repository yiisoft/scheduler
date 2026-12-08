# Upgrading Instructions for Yii Scheduler

This file contains the upgrade notes. These notes highlight changes that could break your
application when you upgrade the package from one version to another.

## 1.0.0

- A stateful schedule is now planned by one process at a time. Two `schedule:work` daemons over
  one schedule and one shared state used to take alternate ticks of it; the second one now
  plans nothing and waits for the first to stop. Nothing changes for `schedule:run` from cron,
  which hands the schedule back as its tick ends, nor for servers that keep a state of their
  own, which are each planning a schedule of their own as far as this goes. Where the alternating
  behaviour was what you wanted, give each process a schedule of its own name.

  This is a contract between the processes of one host, not failover between servers. A daemon
  that was killed is replaced at once where the next process can see that it is gone, which
  takes ext-posix and the same host, and one that is still there keeps its schedule however
  long it has had nothing to do. A daemon that cannot be asked about, on a host without
  ext-posix or on another server sharing the state, holds its schedule until the replacement
  window runs out, a day by default. Set `Schedule::replaceOwnerAfter()` shorter where a faster
  takeover is worth more than the certainty that the process is gone, keeping it longer than
  the slowest tick.

- A stateful schedule with no `Schedule::lock()` is now locked by a file in the temporary
  directory of the system, a `Yiisoft\Scheduler\Lock\FileLock` named after the schedule. It
  used to run with no lock at all, and two processes of one host could be in the same tick at
  once; the second now skips that tick, as it does under any other lock, and with `--sequential`
  the lock is held for as long as the tasks of the tick take. A scheduler that cannot open the
  file fails with a `RuntimeException`. Two applications on one host that keep states of their
  own and share a schedule name share the file as well: give each a lock of its own, for
  example `->lock(new FileLock($path))`. A schedule given a lock is unaffected.

- The checkpoint of a schedule is kept under its name with surrounding and doubled whitespace
  taken out and in lower case, the same name its owner is found by. Nothing changes for a name
  already written that way, `default` included. A checkpoint written under any other spelling
  is still read by a process whose schedule is spelled exactly as it was then, for as long as
  nothing has been written under the new key, and everything recorded from then on goes under
  the new key. Keep the spelling through the upgrade: a process given another spelling of the
  name does not find the old checkpoint and starts from now. Two schedules of one `Scheduler`
  whose names differ only in whitespace or case are now refused as one name registered twice.

- A claimed run now records the trigger and the task to run it was claimed under, or the
  `Schedule::revision()` where one is set, and is taken back only by a process that has the
  same. A run left claimed by a process that died used to be made again by whatever the task of
  that identifier had become. It is now left in the record, unmade, when a task named with
  `RecurringTask::withId()` was given another trigger or another task to run, or when the
  schedule was given another revision. Claims written before the upgrade carry nothing of the
  kind and are taken back as before.

- `Schedule::lock()` takes a `Yiisoft\Scheduler\Lock\LockInterface` rather than a
  `Yiisoft\Mutex\MutexInterface`, so a schedule can be locked without installing yiisoft/mutex.
  Wrap an existing mutex: `->lock(new MutexLock($mutex))`. `Schedule::getMutex()` is renamed to
  `getLock()`; it is internal and read by the checkpoint.

- `symfony/console` is no longer a dependency of this package. A schedule that runs tasks named
  as console commands, or that uses the bundled `schedule:run`, `schedule:work` and
  `schedule:list` commands, now requires it in the application: `composer require
  symfony/console`. An application on `yiisoft/yii-console` already has it.

- `CallableTaskHandler` no longer runs console commands and no longer takes an `Application`.
  The new `ConsoleTaskHandler` does, with the handler for everything else behind it:
  `new ConsoleTaskHandler($application, new CallableTaskHandler())`. The bundled configuration
  builds that chain by itself; only an application constructing the handler by hand has to
  change. `QueueTaskHandler` now takes any `TaskHandlerInterface` as its fallback rather than a
  `CallableTaskHandler`, and passes on everything it does not recognise instead of refusing it,
  so a handler of the application placed behind it is reached. The handler at the back of the
  chain is the one that answers for a task nobody runs.

- `QueueTaskHandler` checks for a message before it checks for a callable, so an object that is
  both a `MessageInterface` and invokable is now pushed to the queue rather than invoked in
  place. No message class of yiisoft/queue is invokable; an application whose own message class
  is affects only that class.

- `ScheduleProviderInterface` is removed. Nothing in the package implemented, consumed or
  registered it. A schedule built at run time, from a database or anywhere else, is passed to
  `Scheduler` as any other schedule is.

- The generated identifier has changed for three kinds of task, because what decides when they
  run is now part of it: a cron task carries the timezone its expression is read in, a task
  triggered by a `PeriodicTrigger` with an anchor or an end date carries those dates, and a
  queue message task carries the payload of its message. A stateful schedule holding such a
  task reads its new identifier as a task it has never seen: the record written under the old
  one is left behind and the task starts from the position of the schedule. Give those tasks an
  identifier of their own with `RecurringTask::withId()` to keep them where they were, and
  delete the orphaned checkpoint entries from the cache. Tasks identified by `withId()`, cron
  tasks left to the default timezone and intervals left to the default anchor with no end date
  are unaffected.

  `RecurringTask::cron('0 9 * * *', $task, 'UTC')` and `RecurringTask::cron('0 9 * * *', $task)`
  are two identifiers even where the default timezone is UTC and the two run at the same times:
  the first names a timezone and the second takes whichever one the process is set to.

- `Scheduler::run()` now forks a child process per due task by default. Anyone calling it
  directly gets the forked behaviour described in the README: `PostRunEvent` and the `after`
  listeners receive `null` instead of the handler's result, a task failure surfaces as a
  `RuntimeException` about the child's exit status rather than the original exception, and a
  handler must not reuse a connection opened before the fork. Pass `false` as the second
  argument to keep running due tasks one after another in the scheduler process, which is what
  `schedule:work --sequential` does.
