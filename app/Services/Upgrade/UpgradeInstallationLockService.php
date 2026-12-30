<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

use Illuminate\Support\Facades\File;

/**
 * Serializes `instituta:upgrade` with one flock on disk for processes that share
 * this installation's `storage/` tree, independent of CACHE_PREFIX or whether
 * `cache_locks` exists yet. Hosts with another storage root against the same
 * database need an operational guard (one deploy at a time).
 */
final class UpgradeInstallationLockService
{
    private mixed $handle = null;

    /**
     * @param  int  $maximumSeconds  Recorded in the lock file for operators; not a wall-clock flock expiry.
     */
    public function acquire(int $maximumSeconds): bool
    {
        if ($this->handle !== null) {
            return true;
        }

        $path = storage_path('framework/upgrade/installation.lock');
        File::ensureDirectoryExists(dirname($path));

        $handle = fopen($path, 'c+');

        if ($handle === false) {
            return false;
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }

        ftruncate($handle, 0);
        fwrite($handle, json_encode([
            'pid' => getmypid(),
            'started_at' => time(),
            'maximum_seconds' => $maximumSeconds,
        ], JSON_THROW_ON_ERROR));
        fflush($handle);

        $this->handle = $handle;

        return true;
    }

    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }

        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }
}
