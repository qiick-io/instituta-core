<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Source;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Where the bytes of brain assets live (#311): a content-addressed copy on the configured private
 * disk under the source organisation, written by the sync and read by the asset route. Copying at sync
 * time decouples the app from the source's checkout: Git mirrors move between refs and local
 * folders change under the app, while a hash keeps pointing at the bytes that were indexed.
 * Ordinary files share a copy within the organisation. Protected copies are stored per source
 * so source removal and client erasure can remove them together with their records.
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
    public function store(string $organisationId, string $absolutePath, string $sha256, ?string $protectedSourceId = null): void
    {
        if (! $this->isValidHash($sha256) || ! is_file($absolutePath)) {
            return;
        }

        $objectPath = $this->files->scopedPath($organisationId, $this->relativePath($sha256, $protectedSourceId), self::PREFIX);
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
    public function stream(string $organisationId, string $sha256, array $headers, ?string $protectedSourceId = null): StreamedResponse
    {
        abort_unless($this->isValidHash($sha256), 404);

        return $this->files->stream($organisationId, $this->relativePath($sha256, $protectedSourceId), self::PREFIX, $headers);
    }

    /** Source-local copies can be erased even when only an old revision used one. */
    public function erasePersonalData(Source $source): void
    {
        $path = $this->files->scopedPath($source->organisation_id, $this->protectedPrefix($source->id), self::PREFIX);

        if (! $this->files->disk()->deleteDirectory($path)) {
            throw new RuntimeException('Could not erase private source assets.');
        }
    }

    /** Copies a protected asset into an authorised export and verifies the exported bytes. */
    public function copyForExport(string $organisationId, string $sourceId, string $sha256, string $destination): void
    {
        if (! $this->isValidHash($sha256)) {
            throw new RuntimeException('The protected attachment has an invalid digest.');
        }

        $object = $this->files->scopedPath($organisationId, $this->relativePath($sha256, $sourceId), self::PREFIX);
        File::ensureDirectoryExists(dirname($destination));
        $input = $this->files->disk()->readStream($object);
        if (! is_resource($input)) {
            throw new RuntimeException('The protected attachment cannot be read for export.');
        }

        try {
            $output = fopen($destination, 'wb');
            if ($output === false) {
                throw new RuntimeException('The protected attachment could not be written to the export.');
            }

            try {
                if (stream_copy_to_stream($input, $output) === false) {
                    throw new RuntimeException('The protected attachment could not be written to the export.');
                }
            } finally {
                fclose($output);
            }
        } finally {
            fclose($input);
        }

        if (hash_file('sha256', $destination) !== $sha256) {
            throw new RuntimeException('The exported attachment does not match the protected original.');
        }
    }

    private function relativePath(string $sha256, ?string $protectedSourceId): string
    {
        $prefix = $protectedSourceId === null ? self::PREFIX : $this->protectedPrefix($protectedSourceId).'/';

        return $prefix.substr($sha256, 0, 2).'/'.$sha256;
    }

    private function protectedPrefix(string $sourceId): string
    {
        abort_unless(Str::isUuid($sourceId), 404);

        return self::PREFIX.'protected/'.$sourceId;
    }

    /**
     * Only a full lowercase SHA-256 names a blob, so a hash can never walk out of the folder.
     */
    private function isValidHash(string $sha256): bool
    {
        return preg_match('/\A[a-f0-9]{64}\z/', $sha256) === 1;
    }
}
