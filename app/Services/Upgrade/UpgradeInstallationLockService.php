<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

use Illuminate\Support\Facades\File;

/**
 * Serializes `instituta:upgrade` with one flock on disk so every process agrees,
 * independent of CACHE_PREFIX or whether `cache_locks` exists yet.
 */
final class UpgradeInstallationLockService
{
    private mixed $handle = null;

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
