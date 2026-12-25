<?php

declare(strict_types=1);

namespace App\Brain\Adapters;

use App\Brain\Contracts\BrainAdapterContract;
use App\Brain\Data\CitationData;
use App\Brain\Data\ItemData;
use App\Brain\Data\LinkEdgeData;
use App\Brain\Data\ManifestData;
use App\Brain\Data\ReadRequestData;
use App\Brain\Data\RuleApplicabilityData;
use App\Brain\Data\SectionData;
use App\Brain\Data\ValidationIssueData;
use App\Brain\Enums\ItemRelationEnum;
use App\Brain\Enums\ItemRelationOriginEnum;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Brain\Support\FrontmatterParser;
use App\Brain\Support\MarkdownStructureParser;
use App\Brain\Support\ObsidianSyntaxParser;
use App\Brain\Support\PathHelper;
use InvalidArgumentException;

class MarkdownAdapter implements BrainAdapterContract
{
    public function __construct(
        private readonly FrontmatterParser $frontmatterParser = new FrontmatterParser,
        private readonly MarkdownStructureParser $structureParser = new MarkdownStructureParser,
    ) {}

    public function name(): string
    {
        return 'markdown';
    }

    public function supports(string $relativePath, string $contents): bool
    {
        return PathHelper::extension($relativePath) === 'md';
    }

    public function readFile(
        string $absolutePath,
        string $relativePath,
        string $contents,
        ReadRequestData $request,
        ?ManifestData $manifest,
    ): array {
        unset($absolutePath);

        $parsed = $this->frontmatterParser->parse($contents);
        $frontmatter = $parsed['frontmatter'];
        $body = $parsed['body'];

        $structure = $this->structureParser->parse($body, $relativePath);
        $frontmatter = $this->withSupersession($frontmatter, $body, $structure['superseded_by']);
        $issues = [];
        foreach ($structure['issues'] as $issue) {
            $issues[] = new ValidationIssueData(
                path: $issue['path'],
                code: $issue['code'],
                message: $issue['message'],
            );
        }

        if ($parsed['parse_error']) {
            $issues[] = new ValidationIssueData(
                path: $relativePath,
                code: 'frontmatter_unparseable',
                message: 'Frontmatter fences were present but YAML could not be parsed.',
            );
        }

        $declaredVisibility = $this->declaredVisibility($frontmatter, $manifest);
        if (isset($frontmatter['visibility']) && VisibilityEnum::tryFromLoose($frontmatter['visibility']) === null) {
            $issues[] = new ValidationIssueData(
                path: $relativePath,
                code: 'visibility_invalid',
                message: 'Unknown visibility value.',
            );
        }

        $title = $this->stringField($frontmatter, 'title')
            ?? $this->firstHeading($body)
            ?? PathHelper::filename($relativePath);

        $summary = $this->stringField($frontmatter, 'summary')
            ?? $this->structureParser->firstParagraphSummary($body, fallback: $title);

        $stableKey = $this->stringField($frontmatter, 'stable_key')
            ?? $this->stringField($frontmatter, 'permalink')
            ?? $this->stringField($frontmatter, 'key')
            ?? $this->defaultStableKey($relativePath);

        $type = $this->stringField($frontmatter, 'type') ?? 'note';
        $area = $this->stringField($frontmatter, 'area') ?? $this->areaFromPath($relativePath);

        $declaredTags = array_map(static fn (string $tag): string => ltrim($tag, '#'), ObsidianSyntaxParser::names($frontmatter['tags'] ?? null));
        $aliases = ObsidianSyntaxParser::names($frontmatter['aliases'] ?? null);

        try {
            $applicability = RuleApplicabilityData::fromFrontmatter($frontmatter);
        } catch (InvalidArgumentException $exception) {
            $applicability = null;
            $issues[] = new ValidationIssueData($relativePath, 'invalid_rule_applicability', $exception->getMessage());
        }

        $explicitLinks = $this->explicitLinks($relativePath, $frontmatter['relations'] ?? [], $issues);

        $item = new ItemData(
            path: $relativePath,
            stableKey: $stableKey,
            title: $title,
            summary: $summary,
            type: $type,
            area: $area,
            visibility: $request->itemVisibility($declaredVisibility),
            adapter: $this->name(),
            citation: new CitationData(
                source: $request->source,
                path: $relativePath,
                section: null,
                commit: $request->commit,
            ),
            resolutionKey: $this->stringField($frontmatter, 'resolution_key'),
            decisionDate: $this->stringField($frontmatter, 'decision_date'),
            effectiveDate: $this->stringField($frontmatter, 'effective_date'),
            reviewDate: $this->stringField($frontmatter, 'review_date'),
            tags: array_values(array_unique([...$declaredTags, ...$structure['tags']])),
            frontmatter: $frontmatter,
            sections: $this->withSearchTerms($structure['sections'], $aliases, $declaredTags),
            tables: [],
            edges: [...$explicitLinks, ...$structure['edges']],
            body: $body,
            applicability: $applicability,
            declaredVisibility: $declaredVisibility,
        );

        return [
            'items' => [$item],
            'skipped' => [],
            'issues' => $issues,
        ];
    }

    /**
     * Search reads section text, so aliases and frontmatter tags join the opening section. Its markdown stays as written.
     *
     * @param  list<SectionData>  $sections
     * @param  list<string>  $aliases
     * @param  list<string>  $tags
     * @return list<SectionData>
     */
    private function withSearchTerms(array $sections, array $aliases, array $tags): array
    {
        $terms = array_filter([
            $aliases === [] ? null : 'Aliases: '.implode(', ', $aliases),
            $tags === [] ? null : 'Tags: '.implode(', ', $tags),
        ]);

        if ($sections === [] || $terms === []) {
            return $sections;
        }

        $opening = $sections[0];
        $sections[0] = new SectionData(
            anchor: $opening->anchor,
            heading: $opening->heading,
            level: $opening->level,
            position: $opening->position,
            body: trim($opening->body."\n".implode("\n", $terms)),
            blocks: $opening->blocks,
            markdown: $opening->markdown,
            startLine: $opening->startLine,
            endLine: $opening->endLine,
        );

        return $sections;
    }

    /**
     * Normalize lifecycle declarations for every reader while leaving the source text intact.
     *
     * @param  array<string, mixed>  $frontmatter
     * @return array<string, mixed>
     */
    private function withSupersession(array $frontmatter, string $body, ?string $relation): array
    {
        $successor = $frontmatter['superseded_by'] ?? null;
        if (is_string($successor) && trim($successor) !== '') {
            return $frontmatter;
        }

        if ($relation !== null) {
            $frontmatter['superseded_by'] = $relation;

            return $frontmatter;
        }

        // A banner must be the first content, optionally after the note title or a callout marker.
        $withoutTitle = preg_replace('/\A\s*#\h+[^\r\n]+\R/u', '', $body) ?? $body;
        $opening = preg_replace('/\A\s*>\h*(?:\[![^\]\r\n]+\]\h*(?:\R\h*>\h*)?)?/u', '', $withoutTitle) ?? $withoutTitle;
        if (preg_match('/\A\s*(?:\*\*|__)?(?:(?:Partly|Partially)\h+)?Superseded(?:\*\*|__)?(?=$|\h*(?:\R|by\b|[.:\[(—–-]))(?<notice>[^\r\n]*)/iu', $opening, $banner) === 1) {
            $frontmatter['status'] = ItemStatusEnum::Superseded->value;
            if (preg_match('/\[\[([^\]|]+)(?:\|[^\]]+)?\]\]/', $banner['notice'], $target) === 1 && trim($target[1]) !== '') {
                $frontmatter['superseded_by'] = trim($target[1]);
            }
        }

        return $frontmatter;
    }

    /**
     * @param  list<ValidationIssueData>  $issues
     * @return list<LinkEdgeData>
     */
    private function explicitLinks(string $path, mixed $rawRelations, array &$issues): array
    {
        if (! is_array($rawRelations) || ! array_is_list($rawRelations)) {
            $issues[] = new ValidationIssueData($path, 'invalid_relation', 'relations must be a list of relation and target objects.');

            return [];
        }

        $links = [];

        foreach ($rawRelations as $rawRelation) {
            $verb = is_array($rawRelation) ? ($rawRelation['relation'] ?? null) : null;
            $relation = is_string($verb) ? ItemRelationEnum::tryFrom($verb) : null;
            $target = is_array($rawRelation) ? ($rawRelation['target'] ?? null) : null;

            if ($relation === null || ! is_string($target) || trim($target) === '') {
                $issues[] = new ValidationIssueData($path, 'invalid_relation', 'Provide a known relation and a non-empty item reference.');

                continue;
            }

            $links[] = new LinkEdgeData($path, trim($target), $relation->value, origin: ItemRelationOriginEnum::Explicit);
        }

        return $links;
    }

    /**
     * @param  array<string, mixed>  $frontmatter
     */
    protected function declaredVisibility(array $frontmatter, ?ManifestData $manifest): ?VisibilityEnum
    {
        return VisibilityEnum::tryFromLoose($frontmatter['visibility'] ?? null) ?? $manifest?->defaultVisibility;
    }

    /**
     * @param  array<string, mixed>  $frontmatter
     */
    protected function stringField(array $frontmatter, string $key): ?string
    {
        $value = $frontmatter[$key] ?? null;

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    protected function firstHeading(string $body): ?string
    {
        if (preg_match('/^#\s+(.+)$/m', $body, $matches) === 1) {
            return trim($matches[1]);
        }

        return null;
    }

    protected function defaultStableKey(string $relativePath): string
    {
        $withoutExt = preg_replace('/\.md$/i', '', $relativePath) ?? $relativePath;

        return str_replace('\\', '/', $withoutExt);
    }

    protected function areaFromPath(string $relativePath): string
    {
        return PathHelper::areaFromPath($relativePath);
    }
}
