<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use DirectoryIterator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/**
 * Keeps indexed source reads inside an approved import directory or the source's Git workspace.
 *
 * @phpstan-type SourcePathState array{dev: int, ino: int, mode: int, nlink: int, size: int, mtime: int, ctime: int}
 */
final class SourcePathService
{
    private const int FILE_TYPE_MASK = 0170000;

    private const int DIRECTORY = 0040000;

    private const int REGULAR_FILE = 0100000;

    private const string SOURCE_CHANGED = 'Local source changed while it was being read.';

    public function root(?string $path, bool $shouldRequireCanonical = false): string
    {
        $directory = $this->realDirectory($path);
        $privateStorage = realpath(storage_path('app/instituta')) ?: storage_path('app/instituta');

        if ($shouldRequireCanonical && $directory !== $path) {
            throw new InvalidArgumentException(self::SOURCE_CHANGED);
        }

        if ($directory !== null && ! $this->isWithin($directory, $privateStorage) && ! $this->isWithin($privateStorage, $directory)) {
            foreach ((array) config('instituta.ingest.local_source_roots', []) as $root) {
                $base = is_string($root) ? $this->realDirectory($root) : null;

                if ($base !== null && $this->isWithin($directory, $base)) {
                    return $directory;
                }
            }
        }

        throw new InvalidArgumentException('Local source must be a directory inside the configured import location.');
    }

    public function subdirectory(string $root, ?string $relativePath): string
    {
        $root = $this->realDirectory($root);
        $directory = $root === null || $relativePath === null || $relativePath === '' ? $root : $this->realDirectory($root.DIRECTORY_SEPARATOR.$relativePath);

        if ($root === null || $directory === null || ! $this->isWithin($directory, $root)) {
            throw new InvalidArgumentException('Source subpath must be a directory inside the source.');
        }

        return $directory;
    }

    public function assertNetworkRemote(?string $remote): void
    {
        app(GitSourceSyncService::class)->validateRemote($remote);
    }

    /** @return SourcePathState */
    public function directoryState(string $directory): array
    {
        $state = $this->pathState($directory);

        if (($state['mode'] & self::FILE_TYPE_MASK) !== self::DIRECTORY) {
            throw new InvalidArgumentException(self::SOURCE_CHANGED);
        }

        return $state;
    }

    /**
     * Copies a local tree to a private workspace so downstream readers never reopen the mutable source.
     *
     * @param  SourcePathState  $expectedDirectory
     * @param  (Closure(string, string, SourcePathState, resource|null): bool)|null  $reuseFile  Receives a validated handle only when comparing bytes.
     */
    public function copyLocalTree(string $directory, string $destination, array $expectedDirectory, bool $shouldIncludeGit = true, ?Closure $reuseFile = null): void
    {
        if ($this->directoryState($directory) !== $expectedDirectory) {
            throw new InvalidArgumentException(self::SOURCE_CHANGED);
        }

        if (! @mkdir($destination, 0700, true)) {
            throw new RuntimeException('Could not create a private source workspace.');
        }

        try {
            $this->copyDirectoryEntries($directory, $destination, $expectedDirectory, $shouldIncludeGit, $reuseFile);
        } catch (Throwable $exception) {
            File::deleteDirectory($destination);

            throw $exception;
        }
    }

    /**
     * @param  SourcePathState  $expectedDirectory
     * @param  (Closure(string, string, SourcePathState, resource|null): bool)|null  $reuseFile
     */
    private function copyDirectoryEntries(string $directory, string $destination, array $expectedDirectory, bool $shouldIncludeGit, ?Closure $reuseFile): void
    {
        $entries = new DirectoryIterator($directory);

        if ($this->directoryState($directory) !== $expectedDirectory) {
            throw new InvalidArgumentException(self::SOURCE_CHANGED);
        }

        foreach ($entries as $entry) {
            if ($entry->isDot()) {
                continue;
            }

            $origin = $entry->getPathname();
            $name = $entry->getFilename();
            $target = $destination.DIRECTORY_SEPARATOR.$name;
            $state = $this->pathState($origin);

            if (($state['mode'] & self::FILE_TYPE_MASK) === self::DIRECTORY) {
                if ($shouldIncludeGit || $name !== '.git') {
                    $this->copyLocalTree($origin, $target, $state, $shouldIncludeGit, $reuseFile);
                }
            } else {
                $this->copyLocalFile($origin, $target, $state, $reuseFile);
            }
        }

        if ($this->directoryState($directory) !== $expectedDirectory) {
            throw new InvalidArgumentException(self::SOURCE_CHANGED);
        }
    }

    /**
     * @param  SourcePathState  $expectedFile
     * @param  (Closure(string, string, SourcePathState, resource|null): bool)|null  $reuseFile
     */
    private function copyLocalFile(string $origin, string $target, array $expectedFile, ?Closure $reuseFile): void
    {
        if (($expectedFile['mode'] & self::FILE_TYPE_MASK) !== self::REGULAR_FILE) {
            throw new InvalidArgumentException('Indexed local sources must contain regular files and directories.');
        }

        // A hard-linked inode can also be named outside the approved import directory.
        if ($expectedFile['nlink'] > 1) {
            Log::warning('Skipped a hard-linked file in an indexed local source.');

            return;
        }

        if ($reuseFile !== null && $reuseFile($origin, $target, $expectedFile, null)) {
            if ($this->pathState($origin) !== $expectedFile) {
                throw new InvalidArgumentException(self::SOURCE_CHANGED);
            }

            return;
        }

        $source = @fopen($origin, 'rb');
        if ($source === false) {
            throw new InvalidArgumentException(self::SOURCE_CHANGED);
        }

        try {
            // Validate the opened handle before consuming bytes, then read through that same handle.
            $opened = fstat($source);
            if ($opened === false || $this->statState($opened) !== $expectedFile || $this->pathState($origin) !== $expectedFile) {
                throw new InvalidArgumentException(self::SOURCE_CHANGED);
            }

            if ($reuseFile === null || ! $reuseFile($origin, $target, $expectedFile, $source)) {
                $destination = @fopen($target, 'xb');
                if ($destination === false) {
                    throw new RuntimeException('Could not write a private source workspace.');
                }

                try {
                    $bytes = stream_copy_to_stream($source, $destination);
                } finally {
                    fclose($destination);
                }

                if ($bytes !== $expectedFile['size']) {
                    throw new InvalidArgumentException(self::SOURCE_CHANGED);
                }
            }

            $opened = fstat($source);
            if ($opened === false || $this->statState($opened) !== $expectedFile || $this->pathState($origin) !== $expectedFile) {
                throw new InvalidArgumentException(self::SOURCE_CHANGED);
            }
        } finally {
            fclose($source);
        }
    }

    /** @return SourcePathState */
    private function pathState(string $path): array
    {
        clearstatcache(true);
        $before = @lstat($path);
        clearstatcache(true);
        $resolved = realpath($path);
        $stat = @lstat($path);

        if ($resolved !== $path || $before === false || $stat === false || $this->statState($before) !== $this->statState($stat)) {
            throw new InvalidArgumentException(self::SOURCE_CHANGED);
        }

        return $this->statState($stat);
    }

    /**
     * @param  SourcePathState  $stat
     * @return SourcePathState
     */
    private function statState(array $stat): array
    {
        return [
            'dev' => $stat['dev'],
            'ino' => $stat['ino'],
            'mode' => $stat['mode'],
            'nlink' => $stat['nlink'],
            'size' => $stat['size'],
            'mtime' => $stat['mtime'],
            'ctime' => $stat['ctime'],
        ];
    }

    /** Refuses nested links before a reader or workspace copy can open them. */
    public function assertNoSymlinks(string $directory): void
    {
        $tree = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($tree as $entry) {
            if ($entry->isLink()) {
                throw new InvalidArgumentException('Indexed sources cannot contain symbolic links.');
            }
        }
    }

    private function realDirectory(?string $path): ?string
    {
        if ($path === null || trim($path) === '' || str_contains($path, "\0")) {
            return null;
        }

        clearstatcache(true);
        $resolved = realpath($path);

        return $resolved !== false && is_dir($resolved) ? $resolved : null;
    }

    private function isWithin(string $path, string $root): bool
    {
        return $path === $root || str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }
}
