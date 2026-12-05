<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Worker;

use Yiisoft\Scheduler\Ledger\LaunchDescription;

use function explode;
use function file_get_contents;
use function gethostname;
use function is_readable;
use function strrpos;
use function substr;
use function trim;

/**
 * Describes a process well enough for {@see LaunchDescription::contradicts()} to tell it apart
 * from another one that later gets the same pid.
 *
 * The planner describes the worker it launched and the worker describes itself, through the
 * same code, so that the two descriptions are taken the same way and only differ where the
 * processes do. The boot id and the start time come from `/proc` and are left out wherever it
 * is not there to read.
 */
final class ProcessDescriber
{
    public static function describe(int $pid): LaunchDescription
    {
        $host = gethostname();

        return new LaunchDescription(
            false === $host ? 'unknown' : $host,
            $pid,
            self::bootId(),
            self::startTime($pid),
        );
    }

    private static function bootId(): ?string
    {
        $file = '/proc/sys/kernel/random/boot_id';

        if (!is_readable($file)) {
            return null;
        }

        $id = @file_get_contents($file);

        return false === $id || '' === trim($id) ? null : trim($id);
    }

    /**
     * The start time of the process in clock ticks since boot: field 22 of its `stat`.
     *
     * Read from after the last closing parenthesis, since the command name before it is in
     * parentheses and may hold spaces and parentheses of its own.
     */
    private static function startTime(int $pid): ?string
    {
        $file = '/proc/' . $pid . '/stat';

        if (!is_readable($file)) {
            return null;
        }

        $stat = @file_get_contents($file);

        if (false === $stat) {
            return null;
        }

        $end = strrpos($stat, ')');

        if (false === $end) {
            return null;
        }

        // Field 3 (the state) is the first after the name, so field 22 is the twentieth.
        $fields = explode(' ', trim(substr($stat, $end + 2)));

        return $fields[19] ?? null;
    }
}
