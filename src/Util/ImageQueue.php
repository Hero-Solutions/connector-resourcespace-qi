<?php

namespace App\Util;

final class ImageQueue
{
    public static function sameMount(string $firstDirectory, string $secondDirectory): bool
    {
        $first = realpath($firstDirectory);
        $second = realpath($secondDirectory);
        if ($first === false || $second === false) {
            return false;
        }
        $firstStat = @stat($first);
        $secondStat = @stat($second);
        if ($firstStat === false || $secondStat === false || $firstStat['dev'] !== $secondStat['dev']) {
            return false;
        }
        if (PHP_OS_FAMILY !== 'Linux' || $first === $second) {
            return true;
        }

        // Two Linux bind mounts can share a device number but still reject a rename between them.
        $mounts = @file('/proc/self/mountinfo', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        return $mounts !== false && self::shareLinuxMount($first, $second, $mounts);
    }

    private static function shareLinuxMount(string $first, string $second, array $mounts): bool
    {
        foreach ($mounts as $line) {
            $fields = explode(' ', $line, 6);
            if (!isset($fields[4])) {
                return false;
            }
            $mount = rtrim(stripcslashes($fields[4]), '/') . '/';
            if (str_starts_with($first . '/', $mount) !== str_starts_with($second . '/', $mount)) {
                return false;
            }
        }
        return $mounts !== [];
    }

    public static function move(string $source, string $destination): bool
    {
        // PHP can fall back to copying into the final filename if rename crosses a mount.
        if (!self::sameMount(dirname($source), dirname($destination))) {
            echo 'Image queue directories must be on the same mount: ' . dirname($source) . ' and ' . dirname($destination) . '.' . PHP_EOL;
            return false;
        }
        clearstatcache(true, $destination);
        return !file_exists($destination) && !is_link($destination) && @rename($source, $destination);
    }
}
