<?php

declare(strict_types=1);

namespace App\Data;

use App\Brain\Data\ManifestData;
use App\Brain\Readers\AssetReader;

/** Selected checkout files and the live item paths whose index entries can be carried forward. */
final readonly class GitSourceSyncPlanData
{
    /**
     * @param  array<string, string>  $blobs
     * @param  list<string>  $paths
     * @param  array<string, true>  $preservedPaths
     * @param  list<array{path: string, reason: string}>  $preservedSkips
     */
    public function __construct(
        public array $blobs,
        public array $paths,
        public array $preservedPaths,
        public ?ManifestData $cachedManifest,
        public string $fingerprint,
        public bool $isIncremental,
        public array $preservedSkips = [],
    ) {}

    /**
     * A sidecar is part of the asset's parse input even though it has no index entry.
     *
     * @param  array<string, string>  $blobs
     */
    public static function sidecarSha(array $blobs, string $path): ?string
    {
        if (! AssetReader::supports($path)) {
            return null;
        }

        return $blobs[$path.'.meta.yml'] ?? $blobs[$path.'.meta.yaml'] ?? null;
    }
}
