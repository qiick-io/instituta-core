<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Keeps indexed source reads inside an approved import directory or the source's Git workspace. */
final class SourcePathService
{
    public function root(?string $path): string
    {
        $directory = $this->realDirectory($path);
        $privateStorage = realpath(storage_path('app/instituta')) ?: storage_path('app/instituta');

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

    /** A Git provider may only name a network remote. Local paths require the Local provider. */
    public function assertNetworkRemote(?string $remote): void
    {
        if ($remote === null || $remote === '' || preg_match('/[\x00-\x20\x7f]/', $remote) === 1) {
            throw new InvalidArgumentException('Git and GitHub sources require a network remote URL.');
        }

        $scheme = parse_url($remote, PHP_URL_SCHEME);
        $host = parse_url($remote, PHP_URL_HOST);
        $isNetworkUrl = is_string($scheme) && in_array(strtolower($scheme), ['http', 'https', 'ssh', 'git'], true) && is_string($host) && $host !== '';
        $isScpRemote = ! str_contains($remote, '://') && ! str_contains($remote, '\\') && ! str_starts_with(strtolower($remote), 'file:')
            && preg_match('/\A(?:[\w.-]+@)?(?:[\w][\w.-]*|\[[0-9a-f:]+\]):[^:]+\z/i', $remote) === 1
            && (DIRECTORY_SEPARATOR !== '\\' || preg_match('/\A[a-z]:/i', $remote) !== 1);

        if (! $isNetworkUrl && ! $isScpRemote) {
            throw new InvalidArgumentException('Git and GitHub sources require a network remote URL.');
        }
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
