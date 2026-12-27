<?php

declare(strict_types=1);

namespace App\Brain\Readers;

use App\Brain\Adapters\BasicMemoryAdapter;
use App\Brain\Adapters\InstitutaAdapter;
use App\Brain\Adapters\MarkdownAdapter;
use App\Brain\Adapters\ShadcnRegistryAdapter;
use App\Brain\Contracts\BrainAdapterContract;
use App\Brain\Data\BrainRepositoryData;
use App\Brain\Data\LinkEdgeData;
use App\Brain\Data\ManifestData;
use App\Brain\Data\ReadRequestData;
use App\Brain\Data\SkippedFileData;
use App\Brain\Data\ValidationIssueData;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Brain\Exceptions\DenylistHitException;
use App\Brain\Exceptions\UnsupportedManifestVersionException;
use App\Brain\Scanners\DenylistScanner;
use App\Brain\Scanners\HiddenMarkupScanner;
use App\Brain\Scanners\SecretPiiScanner;
use App\Brain\Support\ManagedRuleBlocksService;
use App\Brain\Support\PathHelper;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Reads a brain repository from a local folder without the database.
 */
final class BrainReader
{
    private const SUPPORTED_MANIFEST_VERSION = 1;

    /** Files that people expect to find in the brain, reported instead of ignored. */
    private const array UNSUPPORTED_EXTENSIONS = [
        'canvas' => 'unsupported:obsidian-canvas',
        'base' => 'unsupported:obsidian-base',
    ];

    /** @var list<BrainAdapterContract> */
    private array $adapters;

    /**
     * @param  list<BrainAdapterContract>|null  $adapters  Highest priority first
     */
    public function __construct(
        private readonly DenylistScanner $denylistScanner = new DenylistScanner,
        private readonly SecretPiiScanner $secretPiiScanner = new SecretPiiScanner,
        private readonly AssetReader $assetReader = new AssetReader,
        ?array $adapters = null,
    ) {
        $this->adapters = $adapters ?? [
            new ShadcnRegistryAdapter,
            new BasicMemoryAdapter,
            new InstitutaAdapter,
            new MarkdownAdapter,
        ];
    }

    public static function withDefaults(): self
    {
        return new self;
    }

    /**
     * @param  list<string>|null  $paths  Tracked paths selected by the caller, or null to walk the folder.
     */
    public function read(ReadRequestData $request, ?array $paths = null, ?ManifestData $cachedManifest = null): BrainRepositoryData
    {
        $root = PathHelper::normalize($request->path);
        $this->denylistScanner->assertAllowed($request->denylist, [
            $root,
            $request->source,
            basename($root),
        ]);

        if ($paths !== [] && ! is_dir($root)) {
            return new BrainRepositoryData(
                path: $root,
                source: $request->source,
                commit: $request->commit,
                manifest: null,
                items: [],
                edges: [],
                skipped: [],
                issues: [
                    new ValidationIssueData(
                        path: $root,
                        code: 'path_not_directory',
                        message: 'Brain path is not a directory.',
                    ),
                ],
            );
        }

        $issues = [];
        $items = [];
        $edges = [];
        $skipped = [];
        $filesRead = 0;
        $manifest = $cachedManifest;
        if ($paths === null || in_array('instituta.json', $paths, true)) {
            if ($this->denylistScanner->firstMatch($request->denylist, ['instituta.json']) !== null && is_file($root.'/instituta.json')) {
                $skipped[] = new SkippedFileData('[blocked path]', 'denylist');
                $manifest = new ManifestData('instituta', self::SUPPORTED_MANIFEST_VERSION, trustLevel: TrustLevelEnum::Reference);
            } else {
                $manifest = $this->readManifest($root, $issues, $skipped, $filesRead);
            }
        }

        $paths ??= array_map(fn (SplFileInfo $file): string => PathHelper::posixRelative($root, $file->getPathname()), $this->files($root));
        foreach ($paths as $relative) {
            $absolute = $root.'/'.$relative;
            if ($relative === 'instituta.json' || AssetReader::isSidecar($relative)) {
                continue;
            }

            if ($this->denylistScanner->firstMatch($request->denylist, [$relative]) !== null) {
                $skipped[] = new SkippedFileData('[blocked path]', 'denylist');

                continue;
            }

            $pathHits = $this->secretPiiScanner->classify(rawurldecode($relative));
            $reportPath = $pathHits->skipReason() === null ? $relative : '[sensitive path]';

            $pathSkip = $this->secretPiiScanner->skipReasonForPath($relative);
            if ($pathSkip !== null) {
                $skipped[] = new SkippedFileData($reportPath, $pathSkip);

                continue;
            }

            $pathSkip = $pathHits->skipReason($request->allowsPersonalData);
            if ($pathSkip !== null) {
                $skipped[] = new SkippedFileData($reportPath, $pathSkip);

                continue;
            }

            // Images and PDFs enter as assets with metadata only (#311); their sidecars go with them.
            if (AssetReader::supports($relative)) {
                $asset = $this->assetReader->read($absolute, $relative, $request, $manifest, PathHelper::areaFromPath(...));
                $filesRead += $asset['files_read'] ?? 0;

                if ($asset['item'] !== null) {
                    $items[] = $pathHits->hasPersonalData() ? $asset['item']->withPersonalData() : $asset['item'];
                    $this->reportVisibilityCap($request, $asset['item']->declaredVisibility, $asset['item']->hasPersonalData ? '[sensitive path]' : $reportPath, $issues);
                } else {
                    $skipped[] = new SkippedFileData($asset['skip_reason'] === 'denylist' ? '[blocked path]' : $reportPath, $asset['skip_reason'] ?? 'unreadable');
                }

                continue;
            }

            $unsupported = self::UNSUPPORTED_EXTENSIONS[PathHelper::extension($relative)] ?? null;
            if ($unsupported !== null) {
                $skipped[] = new SkippedFileData($reportPath, $unsupported);

                continue;
            }

            if (! $this->isReadableTextCandidate($relative)) {
                continue;
            }

            $filesRead++;
            $contents = @file_get_contents($absolute);
            if ($contents === false) {
                $skipped[] = new SkippedFileData($reportPath, 'unreadable');

                continue;
            }

            if ($this->looksBinary($contents)) {
                $skipped[] = new SkippedFileData($reportPath, 'binary_content');

                continue;
            }

            $contentHits = $this->secretPiiScanner->classify(html_entity_decode($contents, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $contentSkip = $contentHits->skipReason($request->allowsPersonalData);
            if ($contentSkip !== null) {
                $skipped[] = new SkippedFileData($reportPath, $contentSkip);

                continue;
            }

            if (strtolower(basename($relative)) === 'instituta.json') {
                continue;
            }

            $visibleContents = ManagedRuleBlocksService::strip($contents);
            if ($visibleContents !== $contents && trim($visibleContents) === '') {
                continue;
            }

            $adapter = $this->adapterFor($relative, $visibleContents, $manifest);
            if ($adapter === null) {
                continue;
            }

            $result = $adapter->readFile($absolute, $relative, $visibleContents, $request, $manifest);
            $sourceContentHash = $visibleContents === $contents ? null : hash('sha256', $relative."\n".$contents);
            $hasPersonalData = $pathHits->hasPersonalData() || $contentHits->hasPersonalData();
            // Adapters decode YAML and JSON. Check decoded values before publishing any item
            // from the file so escapes cannot hide otherwise detectable material.
            foreach ($result['items'] as $item) {
                $decodedHits = $this->secretPiiScanner->classify(implode("\n", [
                    $item->title,
                    $item->summary,
                    $item->stableKey,
                    $item->body,
                    json_encode($item->frontmatter, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]));
                $decodedSkip = $decodedHits->skipReason($request->allowsPersonalData);

                if ($decodedSkip !== null) {
                    $skipped[] = new SkippedFileData($reportPath, $decodedSkip);

                    continue 2;
                }

                $hasPersonalData = $hasPersonalData || $decodedHits->hasPersonalData();
            }

            foreach ($result['items'] as $item) {
                if ($sourceContentHash !== null) {
                    $item = $item->withSourceContentHash($sourceContentHash);
                }

                if (HiddenMarkupScanner::hasHiddenMarkup(implode("\n", [$item->title, $item->summary, $item->body]))) {
                    $item = $item->withHiddenMarkup();
                    $issues[] = new ValidationIssueData($hasPersonalData ? '[sensitive path]' : $reportPath, 'hidden_markup',
                        'Remove comments or characters hidden in rendered Markdown to restore the document’s configured trust.', severity: 'warning');
                }

                $items[] = $hasPersonalData ? $item->withPersonalData() : $item;
                $this->reportVisibilityCap($request, $item->declaredVisibility, $hasPersonalData ? '[sensitive path]' : $reportPath, $issues);
                foreach ($item->edges as $edge) {
                    $edges[] = $edge;
                }
            }
            // Adapter diagnostics for protected files must not expose their paths or values.
            if (! $hasPersonalData) {
                array_push($skipped, ...$result['skipped']);
                array_push($issues, ...$result['issues']);
            }
        }

        return new BrainRepositoryData(
            path: $root,
            source: $request->source,
            commit: $request->commit,
            manifest: $manifest,
            items: $items,
            edges: $this->uniqueEdges($edges),
            skipped: $skipped,
            issues: $issues,
            filesRead: $filesRead,
        );
    }

    /** @param list<ValidationIssueData> $issues */
    private function reportVisibilityCap(ReadRequestData $request, ?VisibilityEnum $declaration, string $reportPath, array &$issues): void
    {
        $effective = $request->itemVisibility($declaration);
        if ($declaration !== null && $effective !== $declaration) {
            $issues[] = new ValidationIssueData($reportPath, 'visibility_capped', "Requested {$declaration->value} visibility was limited to the source's {$effective->value} visibility.", severity: 'warning');
        }
    }

    /**
     * Validate without requiring a database. Denylist hits fail closed.
     *
     * @return list<ValidationIssueData>
     */
    public function validate(ReadRequestData $request): array
    {
        try {
            $result = $this->read($request);
        } catch (DenylistHitException $exception) {
            return [
                new ValidationIssueData(
                    path: $request->path,
                    code: 'denylist_hit',
                    message: $exception->getMessage(),
                    severity: 'error',
                ),
            ];
        } catch (UnsupportedManifestVersionException $exception) {
            return [
                new ValidationIssueData(
                    path: 'instituta.json',
                    code: 'manifest_version_unsupported',
                    message: $exception->getMessage(),
                    severity: 'error',
                ),
            ];
        }

        return $result->issues;
    }

    /**
     * @param  list<ValidationIssueData>  $issues
     * @param  list<SkippedFileData>  $skipped
     */
    private function readManifest(string $root, array &$issues, array &$skipped, int &$filesRead): ?ManifestData
    {
        $path = $root.'/instituta.json';
        if (! is_file($path)) {
            return null;
        }

        $filesRead++;
        $contents = (string) file_get_contents($path);
        $decoded = json_decode($contents, true);
        $skipReason = $this->secretPiiScanner->skipReasonForContent(
            $contents."\n".json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
        if ($skipReason !== null) {
            $skipped[] = new SkippedFileData('instituta.json', $skipReason);

            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        $version = is_int($decoded['format_version'] ?? null)
            ? $decoded['format_version']
            : (is_numeric($decoded['format_version'] ?? null) ? (int) $decoded['format_version'] : 1);

        if ($version !== self::SUPPORTED_MANIFEST_VERSION) {
            throw new UnsupportedManifestVersionException($version);
        }

        $areas = [];
        if (isset($decoded['areas']) && is_array($decoded['areas'])) {
            foreach ($decoded['areas'] as $area) {
                if (is_string($area)) {
                    $areas[] = $area;
                }
            }
        }

        $trust = is_string($decoded['trust_level'] ?? null) ? TrustLevelEnum::tryFrom($decoded['trust_level']) : null;

        if (array_key_exists('trust_level', $decoded) && $trust === null) {
            $issues[] = new ValidationIssueData('instituta.json', 'invalid_trust_level', 'trust_level must be untrusted, reference, or authoritative.');
            $trust = TrustLevelEnum::Reference;
        }

        return new ManifestData(
            format: is_string($decoded['format'] ?? null) ? $decoded['format'] : 'instituta',
            formatVersion: $version,
            name: is_string($decoded['name'] ?? null) ? $decoded['name'] : null,
            defaultVisibility: VisibilityEnum::tryFromLoose($decoded['default_visibility'] ?? null),
            areas: $areas,
            trustLevel: $trust,
        );
    }

    /**
     * @return list<SplFileInfo>
     */
    private function files(string $root): array
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        $files = [];
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }
            $relative = PathHelper::posixRelative($root, $file->getPathname());
            if (str_starts_with($relative, '.git/')) {
                continue;
            }
            $files[] = $file;
        }

        usort(
            $files,
            static fn (SplFileInfo $a, SplFileInfo $b): int => strcmp($a->getPathname(), $b->getPathname()),
        );

        return $files;
    }

    private function adapterFor(string $relativePath, string $contents, ?ManifestData $manifest): ?BrainAdapterContract
    {
        foreach ($this->adapters as $adapter) {
            if (! $adapter->supports($relativePath, $contents)) {
                continue;
            }

            // With a native manifest, prefer InstitutaAdapter over plain MarkdownAdapter.
            if ($manifest !== null
                && $adapter instanceof MarkdownAdapter
                && ! $adapter instanceof InstitutaAdapter
                && ! $adapter instanceof BasicMemoryAdapter
                && PathHelper::extension($relativePath) === 'md'
            ) {
                continue;
            }

            return $adapter;
        }

        if ($manifest !== null && PathHelper::extension($relativePath) === 'md') {
            return new InstitutaAdapter;
        }

        return null;
    }

    private function isReadableTextCandidate(string $relativePath): bool
    {
        $ext = PathHelper::extension($relativePath);

        return in_array($ext, ['md', 'json', 'yml', 'yaml', 'txt'], true);
    }

    private function looksBinary(string $contents): bool
    {
        if ($contents === '') {
            return false;
        }

        return str_contains(substr($contents, 0, 1024), "\0");
    }

    /**
     * @param  list<LinkEdgeData>  $edges
     * @return list<LinkEdgeData>
     */
    private function uniqueEdges(array $edges): array
    {
        $seen = [];
        $unique = [];
        foreach ($edges as $edge) {
            $key = $edge->fromPath.'|'.$edge->relation.'|'.$edge->target;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[] = $edge;
        }

        return $unique;
    }
}
