<?php

namespace App\Services\Ops;

use RuntimeException;

/**
 * Reads the filesystem's own usage counters for one mounted path.
 *
 * Deliberately not a file walk: the disk guard must stay cheap enough to
 * run on a schedule even while the disk is full, and it must work before
 * Laravel can write a cache file.
 */
class DiskUsage
{
    /** @return float used percentage (0-100) for the mount that holds $path */
    public function percent(string $path): float
    {
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);

        if ($total === false || $free === false || $total <= 0) {
            throw new RuntimeException("Unable to read disk usage for {$path}.");
        }

        return max(0.0, min(100.0, (($total - $free) / $total) * 100));
    }
}
