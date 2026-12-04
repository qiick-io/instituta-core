<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Where the bytes of brain assets live (#311): a content-addressed copy on the configured private
 * disk (`brain-assets/ab/abcdef…`), written by the sync and read by the asset route. Copying at sync
 * time decouples the app from the source's checkout: Git mirrors move between refs and local
 * folders change under the app, while a hash keeps pointing at the bytes that were indexed.
 * Identical files across sources share one copy.
 *
 * ponytail: blobs no item points at any more are not deleted yet; a prune pass belongs here once
 * brains grow large enough for it to matter.
 */
final class BrainAssetStorageService
{
    public function __construct(private readonly PrivateFileStorageService $files = new PrivateFileStorageService) {}

    /**
     * Copies the file at `$absolutePath` in when no copy with that hash exists yet.
     *
     * @side-effect Streams to the private files disk.
     */
    public function store(string $absolutePath, string $sha256): void
    {
        if (! $this->isValidHash($sha256) || $this->has($sha256) || ! is_file($absolutePath)) {
            return;
        }

        $stream = fopen($absolutePath, 'rb');

        if ($stream === false) {
            return;
        }

        try {
            if (! $this->files->disk()->writeStream($this->relativePath($sha256), $stream, ['visibility' => 'private'])) {
                throw new RuntimeException('Could not store the private brain asset.');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function has(string $sha256): bool
    {
        return $this->isValidHash($sha256) && $this->files->disk()->exists($this->relativePath($sha256));
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function stream(string $sha256, array $headers): StreamedResponse
    {
        abort_unless($this->isValidHash($sha256), 404);

        return $this->files->stream($this->relativePath($sha256), $headers);
    }

    private function relativePath(string $sha256): string
    {
        return 'brain-assets/'.substr($sha256, 0, 2).'/'.$sha256;
    }

    /**
     * Only a full lowercase SHA-256 names a blob, so a hash can never walk out of the folder.
     */
    private function isValidHash(string $sha256): bool
    {
        return preg_match('/\A[a-f0-9]{64}\z/', $sha256) === 1;
    }
}
