<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\ManifestData;
use App\Brain\Enums\VisibilityEnum;
use App\Data\GitSourceSyncPlanData;
use App\Models\Item;
use App\Models\Source;
use Illuminate\Support\Collection;

/** Selects files from Git metadata while keeping screening and manifest defaults tied to the published index. */
final class GitSourceSyncPlanService
{
    /**
     * @param  array<string, string>  $blobs
     * @param  list<string>  $denylist
     */
    public function fingerprint(Source $source, array $blobs, array $denylist): string
    {
        $attributes = array_filter($blobs, static fn (string $path): bool => basename($path) === '.gitattributes', ARRAY_FILTER_USE_KEY);

        return hash('sha256', serialize([
            app(IngestFingerprintService::class)->fingerprint(),
            $source->getAttributes()['adapter'],
            $source->default_visibility->value,
            $source->maximum_trust_level->value,
            $source->personal_data_consent_id,
            $denylist,
            $attributes,
        ]));
    }

    /**
     * @param  array<string, string>  $blobs
     * @param  Collection<string, Item>  $current
     */
    public function plan(Source $source, string $mirror, string $readRoot, string $commit, array $blobs, Collection $current, string $fingerprint, bool $canReuse): GitSourceSyncPlanData
    {
        $prefix = $mirror === $readRoot ? '' : substr($readRoot, strlen($mirror) + 1).'/';
        $blobs = $this->within($blobs, $prefix);
        $previousCommit = $source->last_synced_commit;
        /** @var list<array{path: string, reason: string}> $previousSkips */
        $previousSkips = array_values(array_filter((array) ($source->last_sync_report['skipped'] ?? []), static fn (mixed $entry): bool => is_array($entry)
            && is_string($entry['path'] ?? null) && is_string($entry['reason'] ?? null)));
        // Redacted and omitted skips cannot be reconciled with deletions by path.
        $hasUnmappedSkips = ($source->last_sync_report['skipped_omitted'] ?? 0) > 0
            || array_intersect(['[sensitive path]', '[blocked path]'], array_column($previousSkips, 'path')) !== [];
        $canReuse = $canReuse && $previousCommit !== null
            && ($source->last_sync_report['git_manifest_sha'] ?? null) === ($blobs['instituta.json'] ?? null);
        $priorBlobs = $canReuse
            ? ($previousCommit === $commit ? $blobs : app(GitSourceSyncService::class)->ancestorBlobs($mirror, $previousCommit, $commit))
            : null;

        if ($priorBlobs !== null && $previousCommit !== $commit) {
            $priorBlobs = $this->within($priorBlobs, $prefix);
        }

        $pathsToRead = $priorBlobs === null ? $blobs : array_diff_assoc($blobs, $priorBlobs);

        if ($priorBlobs !== null) {
            // A sidecar deletion or update can change an otherwise identical asset.
            foreach (array_keys(array_diff_assoc($priorBlobs, $blobs) + $pathsToRead) as $path) {
                if (preg_match('/\.meta\.ya?ml\z/', (string) $path) !== 1) {
                    continue;
                }

                $assetPath = substr((string) $path, 0, (int) strrpos((string) $path, '.meta.'));
                if (isset($blobs[$assetPath]) && GitSourceSyncPlanData::sidecarSha($blobs, $assetPath) !== GitSourceSyncPlanData::sidecarSha($priorBlobs, $assetPath)) {
                    $pathsToRead[$assetPath] = $blobs[$assetPath];
                }
            }
        }

        $preserved = [];
        $preservedBlobs = [];
        if ($canReuse) {
            $itemsByGitPath = $current->whereNotNull('git_path')->groupBy('git_path');
            foreach ($itemsByGitPath as $path => $items) {
                if (! isset($blobs[$path]) || ($priorBlobs !== null && isset($pathsToRead[$path]))) {
                    continue;
                }

                $sidecar = GitSourceSyncPlanData::sidecarSha($blobs, (string) $path);
                if ($items->contains(fn (Item $item): bool => $item->git_blob_sha !== $blobs[$path] || $item->git_sidecar_sha !== $sidecar)) {
                    $pathsToRead[$path] = $blobs[$path];

                    continue;
                }

                unset($pathsToRead[$path]);
                $preservedBlobs[$path] = true;
                foreach ($items as $item) {
                    $preserved[$item->path] = true;
                }
            }

            if ($hasUnmappedSkips) {
                // A skipped file has no indexed item. Rebuild unknown diagnostics without rereading indexed blobs.
                $knownSkips = array_fill_keys(array_column($previousSkips, 'path'), true);
                $pathsToRead += array_diff_key($blobs, $preservedBlobs, $knownSkips);
            }

            unset($pathsToRead['instituta.json']);
        }

        $visibility = $source->last_sync_report['git_manifest_visibility'] ?? null;
        $cachedManifest = $canReuse && ($source->last_sync_report['git_manifest_parsed'] ?? false) === true
            ? new ManifestData('instituta', 1, defaultVisibility: VisibilityEnum::tryFromLoose($visibility), trustLevel: $source->declaredTrustLevel())
            : null;
        $paths = array_map(strval(...), array_keys($pathsToRead));
        sort($paths, SORT_STRING);

        $preservedSkips = $priorBlobs === null ? [] : array_values(array_filter($previousSkips, static fn (array $entry): bool => isset($blobs[$entry['path']]) && ! isset($pathsToRead[$entry['path']])));

        return new GitSourceSyncPlanData($blobs, $paths, $preserved, $cachedManifest, $fingerprint, $priorBlobs !== null, $preservedSkips);
    }

    /**
     * @param  array<string, string>  $blobs
     * @return array<string, string>
     */
    private function within(array $blobs, string $prefix): array
    {
        if ($prefix === '') {
            return $blobs;
        }

        $relative = [];
        foreach ($blobs as $path => $sha) {
            if (str_starts_with((string) $path, $prefix)) {
                $relative[substr((string) $path, strlen($prefix))] = $sha;
            }
        }

        return $relative;
    }
}
