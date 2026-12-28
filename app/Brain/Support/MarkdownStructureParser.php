<?php

declare(strict_types=1);

namespace App\Brain\Support;

use App\Brain\Data\BlockData;
use App\Brain\Data\LinkEdgeData;
use App\Brain\Data\SectionData;
use App\Brain\Enums\BlockTypeEnum;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Reference\ReferenceInterface;

/**
 * Deterministic section / block / link extraction for markdown bodies.
 */
final class MarkdownStructureParser
{
    public const int SUMMARY_MAX_BYTES = 240;

    public const string SUMMARY_TRUNCATION_MARKER = '…';

    // A cut can drop three bytes of an incomplete UTF-8 character and one trailing space.
    private const int SUMMARY_TRUNCATED_MIN_BYTES = 238;

    private MarkdownParser $parser;

    public function __construct()
    {
        $environment = new Environment([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
        $environment->addExtension(new CommonMarkCoreExtension);
        $this->parser = new MarkdownParser($environment);
    }

    /** Link and image titles, empty links and unused definitions can disappear from the reading view. */
    public function hasHiddenLinks(string $markdown): bool
    {
        $document = $this->parser->parse($markdown);
        $references = $document->getReferenceMap();

        $used = [];
        foreach ($document->iterator() as $node) {
            if ((($node instanceof Link || $node instanceof Image) && $node->getTitle() !== null)
                || ($node instanceof Link && ! $this->hasVisibleLinkLabel($node))) {
                return true;
            }

            $reference = $node->data->get('reference', null);
            if ($reference instanceof ReferenceInterface) {
                $used[spl_object_id($reference)] = true;
            }
        }

        foreach ($references as $reference) {
            if (! isset($used[spl_object_id($reference)]) || $reference->getTitle() !== '') {
                return true;
            }
        }

        return false;
    }

    private function hasVisibleLinkLabel(Link $link): bool
    {
        foreach ($link->iterator() as $node) {
            if ($node instanceof Image
                || ($node instanceof Text || $node instanceof Code) && preg_match('/[^\s\p{Z}]/u', $node->getLiteral()) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{sections: list<SectionData>, edges: list<LinkEdgeData>, issues: list<array{path: string, code: string, message: string}>, superseded_by: string|null, tags: list<string>}
     */
    public function parse(string $body, string $path): array
    {
        $document = $this->parser->parse($body);
        $headings = $this->headings($document);
        $tags = $this->inlineTags($document);

        $sections = [];
        $edges = [];
        $issues = [];
        $successor = null;
        $position = 0;

        $currentHeading = '';
        $currentLevel = 1;
        $currentAnchor = 'body';
        $isRelationsSection = false;
        /** @var list<string> $currentBodyLines */
        $currentBodyLines = [];
        /** @var list<BlockData> $currentBlocks */
        $currentBlocks = [];
        /** @var list<string> $pendingText */
        $pendingText = [];
        $currentStartLine = 1;
        /** @var list<int> $sectionStartLines */
        $sectionStartLines = [];

        foreach ($document->children() as $child) {
            if ($child instanceof Heading) {
                $this->flushSection(
                    $sections,
                    $position,
                    $currentHeading,
                    $currentLevel,
                    $currentAnchor,
                    $currentBodyLines,
                    $currentBlocks,
                    $pendingText,
                );
                $this->recordSectionStart($sections, $sectionStartLines, $currentStartLine);
                $currentStartLine = $child->getStartLine() ?? $currentStartLine;

                $heading = $headings[spl_object_id($child)];
                $currentHeading = $heading['text'];
                $currentLevel = $child->getLevel();
                $currentAnchor = $heading['anchor'];
                $isRelationsSection = $heading['is_relations'];
                $currentBodyLines[] = str_repeat('#', $currentLevel).' '.$heading['body_text'];

                continue;
            }

            $currentBodyLines[] = $this->nodeSourceHint($child);
            if ($isRelationsSection
                && $child instanceof ListBlock && $child->getListData()->type === ListBlock::TYPE_BULLET) {
                $successor ??= $this->supersessionRelation($child);
            }

            if ($child instanceof FencedCode) {
                $this->flushPendingText($pendingText, $currentBlocks);
                $currentBlocks[] = new BlockData(BlockTypeEnum::Code, [
                    'language' => $child->getInfo() !== '' ? $child->getInfo() : null,
                    'source' => $child->getLiteral(),
                ]);

                continue;
            }

            if ($child instanceof Paragraph) {
                $paragraphText = trim($this->plainText($child));
                if ($paragraphText !== '') {
                    $pendingText[] = $paragraphText;
                }
                $this->collectInlineLinks(
                    $child,
                    $path,
                    $currentAnchor,
                    $edges,
                    $issues,
                    $currentBlocks,
                    $pendingText,
                );

                continue;
            }

            $this->collectInlineLinks(
                $child,
                $path,
                $currentAnchor,
                $edges,
                $issues,
                $currentBlocks,
                $pendingText,
            );

            $callout = $child instanceof BlockQuote ? ObsidianSyntaxParser::detachCallout($child) : null;
            if ($callout !== null) {
                $this->flushPendingText($pendingText, $currentBlocks);
                $currentBlocks[] = new BlockData(BlockTypeEnum::Callout, [
                    'kind' => $callout['kind'],
                    'title' => $callout['title'],
                    'text' => implode("\n\n", array_filter(array_map(fn (Node $part): string => trim($this->nodeSourceHint($part)), [...$child->children()]))),
                ]);
            }
        }

        $this->flushSection(
            $sections,
            $position,
            $currentHeading,
            $currentLevel,
            $currentAnchor,
            $currentBodyLines,
            $currentBlocks,
            $pendingText,
        );
        $this->recordSectionStart($sections, $sectionStartLines, $currentStartLine);
        $sections = $this->withSourceMarkdown($sections, $sectionStartLines, $body);

        foreach ($this->wikiLinks($body) as [$target, $relation]) {
            $edges[] = new LinkEdgeData(
                fromPath: $path,
                target: $target,
                relation: $relation,
            );
        }

        return [
            'sections' => $sections,
            'edges' => $this->uniqueEdges($edges),
            'issues' => $issues,
            'superseded_by' => $successor,
            'tags' => $tags,
        ];
    }

    /**
     * Reserve the first occurrence of existing anchors before repairing code-only and repeated
     * anchors. Keep the legacy parent path so descendants retain their original anchors.
     *
     * @return array<int, array{text: string, anchor: string, body_text: string, is_relations: bool}>
     */
    private function headings(Node $document): array
    {
        $headings = [];
        $anchorParts = [];
        $usedAnchors = [];
        $pathsToAssign = [];

        foreach ($document->children() as $child) {
            if (! $child instanceof Heading) {
                if ($headings === []) {
                    $usedAnchors['body'] = true;
                }

                continue;
            }

            $level = $child->getLevel();
            $prose = str_replace("\n", '', $this->plainText($child, includeCode: false));
            $bodyText = $this->plainText($child);
            $text = $prose !== '' ? $prose : str_replace("\n", '', $bodyText);
            $parentParts = array_slice($anchorParts, 0, $level - 1);
            $anchorParts = [...$parentParts, $this->slug($prose)];
            $path = implode('/', $anchorParts);
            $anchor = IndexStringService::fit($path);
            $headingId = spl_object_id($child);

            $headings[$headingId] = [
                'text' => $text,
                'anchor' => $anchor,
                'body_text' => $bodyText,
                'is_relations' => $level === 2 && strcasecmp($prose, 'Relations') === 0,
            ];

            if ($prose === '' && $text !== '') {
                $pathsToAssign[$headingId] = implode('/', [...$parentParts, $this->slug($text)]);
            } elseif (isset($usedAnchors[$anchor])) {
                $pathsToAssign[$headingId] = $path;
            } else {
                $usedAnchors[$anchor] = true;
            }
        }

        $nextSuffixes = [];
        foreach ($headings as $headingId => $heading) {
            $path = $pathsToAssign[$headingId] ?? null;
            if ($path === null) {
                continue;
            }

            $anchor = IndexStringService::fit($path);
            for ($suffix = $nextSuffixes[$path] ?? 2; isset($usedAnchors[$anchor]); $suffix++) {
                $anchor = IndexStringService::fit($path.'-'.$suffix);
            }

            $nextSuffixes[$path] = $suffix;
            $usedAnchors[$anchor] = true;
            $heading['anchor'] = $anchor;
            $headings[$headingId] = $heading;
        }

        return $headings;
    }

    /** The AST limits declarations to actual bullets in the Relations section. */
    private function supersessionRelation(ListBlock $list): ?string
    {
        foreach ($list->children() as $item) {
            $paragraph = $item->firstChild();
            if ($paragraph instanceof Paragraph
                && preg_match('/\Asuperseded_by\s+\[\[([^\]|]+)(?:\|[^\]]+)?\]\]/i', $this->plainText($paragraph), $match) === 1
                && trim($match[1]) !== '') {
                return trim($match[1]);
            }
        }

        return null;
    }

    /**
     * Remembers where the section just flushed starts, keeping one start line per section.
     *
     * @param  list<SectionData>  $sections
     * @param  list<int>  $sectionStartLines
     */
    private function recordSectionStart(array $sections, array &$sectionStartLines, int $startLine): void
    {
        if (count($sections) > count($sectionStartLines)) {
            $sectionStartLines[] = $startLine;
        }
    }

    /**
     * Adds each section's source markdown and line span: from its heading (or line 1 for the text
     * before the first heading) to the line before the next section. Writers edit a section by
     * replacing exactly these lines, so the other sections stay byte for byte as they were.
     *
     * @param  list<SectionData>  $sections
     * @param  list<int>  $sectionStartLines
     * @return list<SectionData>
     */
    private function withSourceMarkdown(array $sections, array $sectionStartLines, string $body): array
    {
        $bodyLines = preg_split('/\r\n|\n|\r/', $body) ?: [];
        $lineCount = count($bodyLines);
        $withMarkdown = [];

        foreach ($sections as $index => $section) {
            $startLine = $sectionStartLines[$index] ?? 1;
            $endLine = isset($sectionStartLines[$index + 1]) ? $sectionStartLines[$index + 1] - 1 : $lineCount;
            $markdown = rtrim(implode("\n", array_slice($bodyLines, $startLine - 1, max(0, $endLine - $startLine + 1))));

            $withMarkdown[] = new SectionData(
                anchor: $section->anchor,
                heading: $section->heading,
                level: $section->level,
                position: $section->position,
                body: $section->body,
                blocks: $section->blocks,
                markdown: $markdown,
                startLine: $startLine,
                endLine: $endLine,
            );
        }

        return $withMarkdown;
    }

    public function firstParagraphSummary(string $body, int $maxLength = self::SUMMARY_MAX_BYTES, string $fallback = ''): string
    {
        $walker = $this->parser->parse($body)->walker();
        while (($event = $walker->next()) !== null) {
            $block = $event->getNode();
            if (! $event->isEntering() || ! $block instanceof Paragraph) {
                continue;
            }

            $lines = explode("\n", $this->plainText($block));
            $prose = explode("\n", $this->plainText($block, includeCode: false));
            $descriptive = array_filter($lines, fn (string $line, int $index): bool => preg_match('/[\p{L}\p{N}]/u', $prose[$index] ?? '') === 1, ARRAY_FILTER_USE_BOTH);
            $summary = trim(preg_replace('/\s+/', ' ', implode(' ', $descriptive)) ?? '');
            if ($summary !== '') {
                $fallback = $summary;
                break;
            }
        }

        return strlen($fallback) <= $maxLength ? $fallback : rtrim(mb_strcut($fallback, 0, $maxLength - 1, 'UTF-8')).self::SUMMARY_TRUNCATION_MARKER;
    }

    /** Existing indexes only retain the marker. A short author-written ellipsis is ordinary prose. */
    public static function hasSummaryTruncationMarker(string $summary): bool
    {
        return strlen($summary) >= self::SUMMARY_TRUNCATED_MIN_BYTES && str_ends_with($summary, self::SUMMARY_TRUNCATION_MARKER);
    }

    /**
     * @param  list<SectionData>  $sections
     * @param  list<string>  $currentBodyLines
     * @param  list<BlockData>  $currentBlocks
     * @param  list<string>  $pendingText
     */
    private function flushSection(
        array &$sections,
        int &$position,
        string $currentHeading,
        int $currentLevel,
        string $currentAnchor,
        array &$currentBodyLines,
        array &$currentBlocks,
        array &$pendingText,
    ): void {
        $this->flushPendingText($pendingText, $currentBlocks);

        if ($currentHeading === '' && $currentBodyLines === [] && $currentBlocks === []) {
            return;
        }

        $sections[] = new SectionData(
            anchor: $currentAnchor,
            heading: $currentHeading !== '' ? $currentHeading : 'Body',
            level: $currentLevel,
            position: $position,
            body: trim(implode("\n", $currentBodyLines)),
            blocks: $currentBlocks,
        );

        $position++;
        $currentBodyLines = [];
        $currentBlocks = [];
    }

    /**
     * @param  list<string>  $pendingText
     * @param  list<BlockData>  $currentBlocks
     */
    private function flushPendingText(array &$pendingText, array &$currentBlocks): void
    {
        if ($pendingText === []) {
            return;
        }

        $text = trim(implode("\n\n", $pendingText));
        $pendingText = [];
        if ($text === '') {
            return;
        }

        $currentBlocks[] = new BlockData(BlockTypeEnum::Text, ['text' => $text]);
    }

    private function slug(string $text): string
    {
        $slug = strtolower(trim($text));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? $slug;

        return trim($slug, '-') ?: 'section';
    }

    private function plainText(Node $node, bool $includeCode = true): string
    {
        $parts = [];
        $this->walk($node, function (Node $descendant) use (&$parts, $includeCode): void {
            if ($descendant instanceof Text || ($includeCode && $descendant instanceof Code)) {
                $parts[] = $descendant->getLiteral();
            } elseif ($descendant instanceof Newline) {
                $parts[] = "\n";
            }
        });

        return $node instanceof Paragraph ? implode('', $parts) : trim(implode('', $parts));
    }

    private function nodeSourceHint(Node $node): string
    {
        if ($node instanceof FencedCode) {
            $info = $node->getInfo();

            return '```'.($info !== '' ? $info : '')."\n".$node->getLiteral().'```';
        }

        return $this->plainText($node);
    }

    /**
     * @param  list<LinkEdgeData>  $edges
     * @param  list<array{path: string, code: string, message: string}>  $issues
     * @param  list<BlockData>  $currentBlocks
     * @param  list<string>  $pendingText
     */
    private function collectInlineLinks(
        Node $node,
        string $path,
        string $section,
        array &$edges,
        array &$issues,
        array &$currentBlocks,
        array &$pendingText,
    ): void {
        $this->walk($node, function (Node $descendant) use (
            $path,
            $section,
            &$edges,
            &$issues,
            &$currentBlocks,
            &$pendingText,
        ): void {
            if ($descendant instanceof Link) {
                $url = $descendant->getUrl();
                if ($url !== '' && ! str_starts_with($url, '#')) {
                    $edges[] = new LinkEdgeData(
                        fromPath: $path,
                        target: $url,
                        relation: 'links_to',
                        fromSection: $section,
                    );
                }
            }

            if ($descendant instanceof Image) {
                $this->flushPendingText($pendingText, $currentBlocks);
                $alt = $descendant->getTitle() ?: $this->plainText($descendant);
                if (trim($alt) === '') {
                    $issues[] = [
                        'path' => $path,
                        'code' => 'image_missing_alt',
                        'message' => sprintf('Image "%s" is missing mandatory alt text.', $descendant->getUrl()),
                    ];
                    $alt = '';
                }
                $currentBlocks[] = new BlockData(BlockTypeEnum::Image, [
                    'path' => $descendant->getUrl(),
                    'alt' => $alt,
                    'caption' => $descendant->getTitle() !== '' ? $descendant->getTitle() : null,
                ]);

                // A picture in the repo is an asset of the brain: the edge lets the sync resolve it,
                // so the page can show it and the asset knows where it is used (#311).
                $url = $descendant->getUrl();
                if ($url !== '' && preg_match('#^(?:[a-z][a-z\d+.-]*:|//|\#)#i', $url) !== 1) {
                    $edges[] = new LinkEdgeData(
                        fromPath: $path,
                        target: $url,
                        relation: 'embeds',
                        fromSection: $section,
                    );
                }
            }
        });
    }

    /**
     * @param  callable(Node): void  $visitor
     */
    private function walk(Node $node, callable $visitor): void
    {
        $visitor($node);
        foreach ($node->children() as $child) {
            $this->walk($child, $visitor);
        }
    }

    /**
     * `![[Target]]` embeds and `[[Target]]` links. A link to a heading of the same note is not an edge.
     *
     * @return list<array{string, 'embeds'|'links_to'}>
     */
    private function wikiLinks(string $body): array
    {
        preg_match_all('/(!?)\[\[([^\]|]+)(?:\|[^\]]+)?\]\]/', $body, $matches, PREG_SET_ORDER);
        $links = [];

        foreach ($matches as [, $mark, $target]) {
            $target = trim($target);
            if (! str_starts_with($target, '#')) {
                $links[] = [$target, $mark === '!' ? 'embeds' : 'links_to'];
            }
        }

        return $links;
    }

    /**
     * Tags in prose. Code is left out, and each block is read alone so that text of two blocks never joins.
     *
     * @return list<string>
     */
    private function inlineTags(Node $document): array
    {
        $tags = [];
        $this->walk($document, function (Node $node) use (&$tags): void {
            if ($node instanceof Paragraph || $node instanceof Heading) {
                array_push($tags, ...ObsidianSyntaxParser::tags($this->plainText($node, includeCode: false)));
            }
        });

        return array_values(array_unique($tags));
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
            $key = $edge->fromPath.'|'.$edge->relation.'|'.$edge->target.'|'.($edge->fromSection ?? '');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[] = $edge;
        }

        return $unique;
    }
}
