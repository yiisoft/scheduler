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
 * Describes a process for {@see LaunchDescription::contradicts()}. Boot id and start time come
 * from `/proc` and are null where it is missing.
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

    /** Field 22 of `/proc/<pid>/stat`, read after the command name, which may hold spaces. */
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

        $fields = explode(' ', trim(substr($stat, $end + 2)));

        return $fields[19] ?? null;
    }
}
