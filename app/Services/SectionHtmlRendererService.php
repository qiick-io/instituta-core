<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Readers\AssetReader;
use App\Brain\Support\IndexStringService;
use App\Brain\Support\ObsidianSyntaxParser;
use Illuminate\Support\Str;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;

/**
 * Renders a section's stored markdown to HTML for the reading view (#241), so people read the
 * entry as written: lists, emphasis, inline code, code blocks, tables and links. Raw HTML in the
 * source is escaped and unsafe links (javascript:, data:) are dropped, so the output is safe to
 * insert. The section's own heading line is left out (the page shows it). Wiki links and relative
 * links that the sync resolved to an item open that item's reading view; unresolved wiki links
 * show their text.
 */
final class SectionHtmlRendererService
{
    private ?GithubFlavoredMarkdownConverter $converter = null;

    /**
     * @param  array<string, string>  $urlsByLinkTarget  Link targets as the sync stored them (`[[Title]]` text or a relative path), mapped to the reading URL of the item they resolved to.
     * @param  array<string, string>  $anchorsByLinkTarget  Section anchors for link targets that name a heading or a block.
     */
    public function render(?string $markdown, array $urlsByLinkTarget = [], array $anchorsByLinkTarget = []): string
    {
        if ($markdown === null || trim($markdown) === '') {
            return '';
        }

        $markdown = preg_replace('/\A#{1,6}[^\n]*\n?/', '', ltrim($markdown, "\n")) ?? $markdown;
        $markdown = self::withoutComments($markdown);
        // Marks the cards of this render until the document is parsed. A note cannot write a marker it cannot guess.
        $cardPrefix = '/embed-card-'.Str::random(32).':';
        $markdown = self::outsideFences($markdown, fn (string $prose): string => $this->replaceWikiLinks(
            ObsidianSyntaxParser::withoutBlockMarkers($prose), $urlsByLinkTarget, $anchorsByLinkTarget, $cardPrefix,
        ));

        $environment = $this->converter()->getEnvironment();
        $document = (new MarkdownParser($environment))->parse($markdown);
        foreach (iterator_to_array($document->iterator(), preserve_keys: false) as $node) {
            if ($node instanceof BlockQuote) {
                $node->data->set(CalloutRendererService::DATA_KEY, ObsidianSyntaxParser::detachCallout($node));
            }

            if (! $node instanceof Image) {
                continue;
            }

            $url = self::resolvedUrl($node->getUrl(), $urlsByLinkTarget, $anchorsByLinkTarget) ?? $node->getUrl();
            if (preg_match('~\A/brain-assets/[a-f0-9-]{36}\z~i', $url) === 1) {
                $node->setUrl($url);

                continue;
            }

            // Requiring a click prevents a Markdown author from observing which readers open the page.
            $isCard = str_starts_with($url, $cardPrefix);
            $link = new Link($isCard ? substr($url, strlen($cardPrefix)) : $url, $node->getTitle());
            $link->data->set('attributes/rel', 'noreferrer');
            if ($isCard) {
                $link->data->set('attributes/data-embed', 'card');
            }

            foreach ($node->children() as $child) {
                $link->appendChild($child);
            }
            $node->replaceWith($link);
        }
        $html = (string) (new HtmlRenderer($environment))->renderDocument($document);

        // Use the original markup to recover fragments even when the indexed target was shortened.
        $html = preg_replace_callback('/\b(href)="([^"]*)"/', static function (array $matches) use ($urlsByLinkTarget, $anchorsByLinkTarget): string {
            $target = html_entity_decode($matches[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $url = self::resolvedUrl($target, $urlsByLinkTarget, $anchorsByLinkTarget);

            if ($url === null && str_starts_with($target, '#')) {
                $fragment = rawurldecode(substr($target, 1));
                $bounded = IndexStringService::fit($fragment);
                $url = $bounded !== $fragment ? '#'.self::encodeFragment($bounded) : null;
            }

            return $url === null ? $matches[0] : $matches[1].'="'.e($url).'"';
        }, $html) ?? $html;

        return trim($html);
    }

    /**
     * The markdown without its HTML comments (#295): markers such as `<!-- qiick-standards:begin -->`
     * are invisible on GitHub, so the reading view hides them too instead of showing them escaped.
     * Comments inside fenced code blocks are code and stay.
     */
    public static function withoutComments(string $markdown): string
    {
        return self::outsideFences($markdown, static fn (string $prose): string => preg_replace('/<!--.*?-->[ \t]*\n?/s', '', $prose) ?? $prose);
    }

    /** @param  callable(string): string  $change */
    private static function outsideFences(string $markdown, callable $change): string
    {
        $parts = preg_split('/(^(?:```|~~~)[^\n]*$)/m', $markdown, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$markdown];
        $inFence = false;

        foreach ($parts as $index => $part) {
            if (preg_match('/\A(?:```|~~~)/', $part) === 1) {
                $inFence = ! $inFence;

                continue;
            }

            if (! $inFence) {
                $parts[$index] = $change($part);
            }
        }

        return implode('', $parts);
    }

    /**
     * Generated-block markers in the markdown (#295): `<!-- name:begin. Note -->` says the block
     * that follows is generated by `name`, with an optional note for whoever edits the file.
     *
     * @return list<array{source: string, note: string}>
     */
    public static function generatedBlocks(string $markdown): array
    {
        preg_match_all('/<!--\s*([\w.\/-]+):begin\b[.:]?\s*(.*?)\s*-->/s', self::fencesBlanked($markdown), $matches, PREG_SET_ORDER);

        return array_map(static fn (array $match): array => [
            'source' => $match[1],
            'note' => trim((string) preg_replace('/\s+/', ' ', $match[2])),
        ], $matches);
    }

    /**
     * The markdown with fenced code blocks emptied, so markers shown as code are not read as markers.
     */
    private static function fencesBlanked(string $markdown): string
    {
        return preg_replace('/^(```|~~~)[^\n]*\n.*?^\1[ \t]*$/ms', '', $markdown) ?? $markdown;
    }

    /**
     * `[[Target]]` and `[[Target|Label]]` become markdown links when the target resolved, their
     * label as plain text otherwise. `![[Target]]` shows an image, or a card that links to anything
     * else. Inline code stays as written.
     *
     * @param  array<string, string>  $urlsByLinkTarget
     * @param  array<string, string>  $anchorsByLinkTarget
     */
    private function replaceWikiLinks(string $markdown, array $urlsByLinkTarget, array $anchorsByLinkTarget, string $cardPrefix): string
    {
        return preg_replace_callback('/(`+)(?!`)(?:(?!\n\h*\n).)*?(?<!`)\1(?!`)(*SKIP)(*F)|(!?)\[\[([^\]|]+)(?:\|([^\]]+))?\]\]/s', static function (array $matches) use ($urlsByLinkTarget, $anchorsByLinkTarget, $cardPrefix): string {
            $isEmbed = $matches[2] === '!';
            $target = trim($matches[3]);
            [$base, $fragment] = [...explode('#', $target, 2), ''];
            $label = trim($matches[4] ?? '');
            // An embed's label can be a display size (`|300` or `|300x200`), which is not a name.
            if ($label === '' || ($isEmbed && preg_match('/\A\d+(?:x\d+)?\z/', $label) === 1)) {
                $label = trim($base) !== '' ? trim($base) : ltrim($fragment, '^');
            }

            $escapedLabel = str_replace(['[', ']'], ['\[', '\]'], $label);
            $url = $base === '' && isset($anchorsByLinkTarget[$target])
                ? '#'.self::encodeFragment($anchorsByLinkTarget[$target])
                : self::resolvedUrl($target, $urlsByLinkTarget, $anchorsByLinkTarget, shouldMatchBase: true);

            return match (true) {
                $url === null => $escapedLabel,
                ! $isEmbed => '['.$escapedLabel.']('.$url.')',
                str_starts_with(AssetReader::mimeType($base) ?? '', 'image/') => '!['.$escapedLabel.']('.explode('#', $url)[0].')',
                default => '!['.$escapedLabel.']('.$cardPrefix.$url.')',
            };
        }, $markdown) ?? $markdown;
    }

    /**
     * @param  array<string, string>  $urlsByLinkTarget
     * @param  array<string, string>  $anchorsByLinkTarget
     */
    private static function resolvedUrl(string $target, array $urlsByLinkTarget, array $anchorsByLinkTarget, bool $shouldMatchBase = false): ?string
    {
        $parts = explode('#', $target, 2);
        $base = $parts[0];
        $fragment = $parts[1] ?? null;
        $url = $urlsByLinkTarget[IndexStringService::fit($target)]
            ?? ($shouldMatchBase ? ($urlsByLinkTarget[IndexStringService::fit($base)] ?? null) : null);

        if ($url === null || $fragment === null) {
            return $url;
        }

        return $url.'#'.self::encodeFragment($anchorsByLinkTarget[IndexStringService::fit($target)] ?? IndexStringService::fit(rawurldecode($fragment)));
    }

    private static function encodeFragment(string $fragment): string
    {
        return str_replace('%2F', '/', rawurlencode($fragment));
    }

    private function converter(): GithubFlavoredMarkdownConverter
    {
        if ($this->converter === null) {
            $this->converter = new GithubFlavoredMarkdownConverter([
                'html_input' => 'escape',
                'allow_unsafe_links' => false,
                'max_nesting_level' => 50,
            ]);
            $this->converter->getEnvironment()->addRenderer(BlockQuote::class, new CalloutRendererService, 10);
        }

        return $this->converter;
    }
}
