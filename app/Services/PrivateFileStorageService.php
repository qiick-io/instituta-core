<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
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

    /** @param array<string, string> $headers */
    public function stream(string $path, array $headers): StreamedResponse
    {
        $stream = $this->disk()->readStream($path);
        abort_unless(is_resource($stream), 404);

        return response()->stream(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, $headers + ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
