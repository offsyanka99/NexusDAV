<?php

namespace App\Services\Dav;

/**
 * The free space of the volume that holds a path (PR 76). A service of its
 * own so tests can give it a value.
 */
class DiskSpace
{
    /**
     * Free bytes, or null when they cannot be read. A path that does not
     * exist yet is read at its nearest parent that does.
     */
    public function free(string $path): ?int
    {
        while ($path !== '' && ! is_dir($path) && dirname($path) !== $path) {
            $path = dirname($path);
        }

        $free = @disk_free_space($path === '' ? '/' : $path);

        return is_float($free) ? (int) $free : null;
    }
}
