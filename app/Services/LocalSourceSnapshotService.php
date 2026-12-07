<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Builds an isolated read tree by copying new bytes and linking only existing private copies.
 * The index still reads and screens the snapshot through the normal reader.
 *
 * @phpstan-import-type SourcePathState from SourcePathService
 */
final class LocalSourceSnapshotService
{
    public function __construct(private readonly SourcePathService $paths = new SourcePathService) {}

    /**
     * Rebuilds copy from the source and still prepare metadata for the next incremental run.
     *
     * @param  SourcePathState  $expectedDirectory
     */
    public function copy(string $sourceId, string $directory, string $snapshot, array $expectedDirectory, bool $canReusePrevious): string
    {
        $this->deleteDisplacedCopy($sourceId);
        $cache = $this->cachePath($sourceId);
        $manifest = $canReusePrevious ? @file_get_contents($cache.'/files.json') : false;
        $previous = $manifest === false ? null : json_decode($manifest, associative: true);
        $previousFiles = is_array($previous['files'] ?? null) ? $previous['files'] : [];
        $previousTime = is_int($previous['captured_at'] ?? null) ? $previous['captured_at'] : 0;
        $capturedAt = time();
        $files = [];

        $this->paths->copyLocalTree($directory, $snapshot.'/tree', $expectedDirectory, shouldIncludeGit: false,
            reuseFile: function (string $origin, string $target, array $state, $source) use ($directory, $cache, $previousFiles, $previousTime, $capturedAt, &$files): bool {
                $key = hash('sha256', $origin);
                $signature = hash('sha256', serialize($state));
                $files[$key] = $signature;

                if (! isset($previousFiles[$key])) {
                    return false;
                }

                // PHP's stat times have one-second precision. Check the bytes when a write
                // could have landed in the same tick as the previous snapshot, or stats differ.
                $hasSameState = $capturedAt >= $previousTime && $signature === $previousFiles[$key]
                    && max($state['mtime'], $state['ctime']) < $previousTime;
                $privateCopy = $cache.'/tree'.substr($origin, strlen($directory));
                if ($hasSameState !== ($source === null)
                    || is_link($privateCopy) || ! is_file($privateCopy) || @filesize($privateCopy) !== $state['size']
                    || ($source !== null && ! $this->hasSameContents($source, $privateCopy, $state['size']))) {
                    return false;
                }

                return @link($privateCopy, $target);
            });

        $metadata = json_encode(['captured_at' => $capturedAt, 'files' => $files], JSON_THROW_ON_ERROR);
        if (@file_put_contents($snapshot.'/files.json', $metadata) !== strlen($metadata)) {
            // The snapshot is still suitable for ingestion. Retention requires complete metadata.
            File::delete($snapshot.'/files.json');
        }

        return $snapshot.'/tree';
    }

    /** A cache miss or a failed rename never prevents publication of a verified index. */
    public function retain(string $sourceId, string $snapshot): void
    {
        if (! is_file($snapshot.'/files.json')) {
            return;
        }

        $cache = $this->cachePath($sourceId);
        $parent = dirname($cache);
        if ((! is_dir($parent) && ! @mkdir($parent, 0700, true))
            || (is_dir($cache) && ! @rename($cache, $parent.'/previous'))
            || ! @rename($snapshot, $cache)) {
            Log::warning('Could not retain the private local source snapshot.');
        }
    }

    /** Source removal, relocation and consent revocation invalidate the private file cache. */
    public function forget(string $sourceId): void
    {
        $cache = dirname($this->cachePath($sourceId));
        if (is_dir($cache) && ! File::deleteDirectory($cache)) {
            throw new RuntimeException('Could not erase the private local source snapshot.');
        }
    }

    /** A displaced tree can be removed outside the database transaction that replaced it. */
    public function deleteDisplacedCopy(string $sourceId): void
    {
        File::deleteDirectory(dirname($this->cachePath($sourceId)).'/previous');
    }

    /** @param resource $source */
    private function hasSameContents($source, string $privateCopy, int $size): bool
    {
        $digest = hash_init('sha256');
        $bytes = hash_update_stream($digest, $source);
        if (! rewind($source) || $bytes !== $size) {
            throw new RuntimeException('Local source changed while it was being read.');
        }

        return hash_final($digest) === @hash_file('sha256', $privateCopy);
    }

    private function cachePath(string $sourceId): string
    {
        return storage_path('app/instituta/local-sources/'.$sourceId.'/current');
    }
}
