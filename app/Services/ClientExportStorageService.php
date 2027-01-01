<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Company;
use FilesystemIterator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/** Stores app-managed client exports and reads older exports or operator-supplied destinations. */
final readonly class ClientExportStorageService
{
    private const string PREFIX = 'client-exports/';

    public function __construct(private PrivateFileStorageService $files) {}

    public function newPath(Company $company): string
    {
        return self::PREFIX.$company->id.'/'.Str::uuid7();
    }

    public function stagingDirectory(): string
    {
        $path = storage_path('framework/cache/export-'.Str::uuid7());
        File::ensureDirectoryExists($path, 0700);

        return $path;
    }

    public function isManaged(string $root): bool
    {
        return preg_match('~\Aclient-exports/[a-f0-9-]{36}/[a-f0-9-]{36}\z~', $root) === 1;
    }

    public function upload(string $directory, string $root): void
    {
        $disk = $this->files->disk();

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $name = substr($file->getPathname(), strlen($directory) + 1);
            if ($disk->putFileAs($root, $file->getPathname(), $name) === false) {
                throw new RuntimeException('Could not write a client export file.');
            }
        }
    }

    public function hasIndex(string $root): bool
    {
        return $this->isManaged($root)
            ? $this->files->disk()->fileExists($root.'/index.json')
            : File::isFile($root.'/index.json');
    }

    public function contents(string $root, string $name): ?string
    {
        return $this->isManaged($root)
            ? $this->files->disk()->get($root.'/'.$name)
            : (File::isFile($root.'/'.$name) ? File::get($root.'/'.$name) : null);
    }

    public function digest(string $root, string $name): ?string
    {
        $stream = $this->open($root, $name);
        if (! is_resource($stream)) {
            return null;
        }

        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }

    public function copyTo(string $root, string $name, string $destination): void
    {
        $stream = $this->open($root, $name);
        if (! is_resource($stream)) {
            throw new InvalidArgumentException('A client export file is missing. Create a new client export.');
        }

        try {
            File::ensureDirectoryExists(dirname($destination), 0700);
            $output = fopen($destination, 'wb');
            if ($output === false) {
                throw new RuntimeException('Could not stage a client export file.');
            }

            try {
                if (stream_copy_to_stream($stream, $output) === false) {
                    throw new RuntimeException('Could not copy a client export file.');
                }
            } finally {
                fclose($output);
            }
        } finally {
            fclose($stream);
        }
    }

    /** Delete only recognised app-managed paths, including pre-object-storage exports. */
    public function deleteManaged(string $root): bool
    {
        if ($this->isManaged($root)) {
            if (! $this->files->disk()->deleteDirectory($root)) {
                throw new RuntimeException('Could not delete the client export.');
            }

            return true;
        }

        // A release can move while the database still names its original storage directory.
        $directory = dirname($root);
        $isReleaseStorage = str_starts_with($directory, '/')
            && str_ends_with($directory, '/storage/instituta/exports')
            && array_intersect(['.', '..'], explode('/', $directory)) === [];
        if (($directory !== storage_path('instituta/exports') && ! $isReleaseStorage)
            || preg_match('/\A[\w-]+-\d{14}-[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', basename($root)) !== 1) {
            return false;
        }

        $deleted = is_link($root) ? File::delete($root) : (! File::isDirectory($root) || File::deleteDirectory($root));
        if (! $deleted) {
            throw new RuntimeException('Could not delete the legacy client export.');
        }

        return true;
    }

    /** @return resource|null */
    private function open(string $root, string $name)
    {
        $path = $root.'/'.$name;
        $stream = $this->isManaged($root) ? $this->files->disk()->readStream($path) : (is_file($path) ? fopen($path, 'rb') : null);

        return is_resource($stream) ? $stream : null;
    }
}
