<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Where the bytes of brain assets live (#311): a content-addressed copy on the configured private
 * disk under the source organisation, written by the sync and read by the asset route. Copying at sync
 * time decouples the app from the source's checkout: Git mirrors move between refs and local
 * folders change under the app, while a hash keeps pointing at the bytes that were indexed.
 * Identical files across sources in the same organisation share one copy.
 *
 * ponytail: blobs no item points at any more are not deleted yet; a prune pass belongs here once
 * brains grow large enough for it to matter.
 */
final class BrainAssetStorageService
{
    private const string PREFIX = 'brain-assets/';

    public function __construct(private readonly PrivateFileStorageService $files = new PrivateFileStorageService) {}

    /**
     * Copies the file at `$absolutePath` in when no copy with that hash exists yet.
     *
     * @side-effect Streams to the private files disk.
     */
    public function store(string $organisationId, string $absolutePath, string $sha256): void
    {
        if (! $this->isValidHash($sha256) || ! is_file($absolutePath)) {
            return;
        }

        $objectPath = $this->files->scopedPath($organisationId, $this->relativePath($sha256), self::PREFIX);
        $disk = $this->files->disk();

        if ($disk->exists($objectPath)) {
            return;
        }

        $stream = fopen($absolutePath, 'rb');

        if ($stream === false) {
            return;
        }

        try {
            if (! $disk->writeStream($objectPath, $stream, ['visibility' => 'private'])) {
                throw new RuntimeException('Could not store the private brain asset.');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function stream(string $organisationId, string $sha256, array $headers): StreamedResponse
    {
        abort_unless($this->isValidHash($sha256), 404);

        return $this->files->stream($organisationId, $this->relativePath($sha256), self::PREFIX, $headers);
    }

    private function relativePath(string $sha256): string
    {
        return self::PREFIX.substr($sha256, 0, 2).'/'.$sha256;
    }

    /**
     * Only a full lowercase SHA-256 names a blob, so a hash can never walk out of the folder.
     */
    private function isValidHash(string $sha256): bool
    {
        return preg_match('/\A[a-f0-9]{64}\z/', $sha256) === 1;
    }
}
