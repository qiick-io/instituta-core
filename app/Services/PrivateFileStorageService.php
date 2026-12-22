<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\Local\LocalFilesystemAdapter;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Opens the app's private object store and streams files after the caller authorises access. */
final class PrivateFileStorageService
{
    public function diskName(): string
    {
        $disk = Config::string('instituta.files_disk', 'local');

        if (! $disk || $disk === 'public' || config('filesystems.disks.'.$disk.'.visibility') === 'public') {
            throw new RuntimeException('INSTITUTA_FILES_DISK must name a private filesystem disk.');
        }

        return $disk;
    }

    public function disk(): FilesystemAdapter
    {
        return Storage::disk($this->diskName());
    }

    /** Existing instance branding may have been stored on the local disk before object storage. */
    public function diskWithLegacyBranding(string $path): FilesystemAdapter
    {
        $disk = $this->disk();

        return $this->diskName() !== 'local' && ! $disk->exists($path)
            ? Storage::disk('local')
            : $disk;
    }

    /**
     * Builds the object key from an authorised organisation and a canonical, relative file path.
     * Rejects segments that a filesystem adapter could reinterpret before it reads or writes.
     */
    public function scopedPath(string $organisationId, string $path, string $prefix): string
    {
        abort_unless(Str::isUuid($organisationId)
            && in_array($prefix, ['brain-assets/', 'logos/companies/', 'logos/products/'], true)
            && str_starts_with($path, $prefix)
            && ! str_contains($path, '\\')
            && preg_match('/[\x00-\x1f\x7f:]/', $path) === 0
            && array_intersect(['', '.', '..'], explode('/', $path)) === [], 404);

        return $this->organisationPrefix($organisationId).$path;
    }

    /** @param array<string, string> $headers */
    public function stream(string $organisationId, string $path, string $prefix, array $headers): StreamedResponse
    {
        $objectPath = $this->scopedPath($organisationId, $path, $prefix);
        $disk = $this->disk();

        if ($disk->getAdapter() instanceof LocalFilesystemAdapter) {
            // A local symlink must not turn a valid object key into a read from another prefix.
            $root = realpath($disk->path(''));
            $resolvedPath = realpath($disk->path($objectPath));
            $scopedPrefix = str_replace('/', DIRECTORY_SEPARATOR, $this->organisationPrefix($organisationId).$prefix);
            abort_unless($root !== false && $resolvedPath !== false
                && str_starts_with($resolvedPath, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$scopedPrefix), 404);
        }

        $stream = $disk->readStream($objectPath);
        abort_unless(is_resource($stream), 404);

        return response()->stream(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, $headers + ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function organisationPrefix(string $organisationId): string
    {
        return 'organisations/'.strtolower($organisationId).'/';
    }
}
