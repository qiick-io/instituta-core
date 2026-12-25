<?php

declare(strict_types=1);

namespace App\Brain\Support;

use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\StringContainerInterface;

/** The parts of Obsidian's markdown that CommonMark has no syntax for. */
final class ObsidianSyntaxParser
{
    /** A tag needs a character that is not a digit, so issue numbers such as #12 stay text. */
    private const string TAG = '/(?<!\S)#(?=[\d\/]*[\p{L}_-])([\p{L}\p{N}_\/-]+)/u';

    /** @return list<string> */
    public static function tags(string $text): array
    {
        preg_match_all(self::TAG, $text, $matches);

        return array_values(array_filter(array_map(static fn (string $tag): string => trim($tag, '/'), $matches[1])));
    }

    /**
     * Frontmatter lists may be a YAML list or one comma-separated string.
     *
     * @return list<string>
     */
    public static function names(mixed $value): array
    {
        $names = [];
        foreach (is_string($value) ? explode(',', $value) : (is_array($value) ? $value : [$value]) as $name) {
            if (is_string($name) || is_int($name) || is_float($name)) {
                $names[] = trim((string) $name);
            }
        }

        return array_values(array_unique(array_filter($names, static fn (string $name): bool => $name !== '')));
    }

    /**
     * Takes the `[!kind] Title` line out of a quote. Null when the quote is not a callout, which leaves it as it was.
     *
     * @return array{kind: string, title: string|null, fold: 'open'|'closed'|null}|null
     */
    public static function detachCallout(BlockQuote $quote): ?array
    {
        $paragraph = $quote->firstChild();
        if (! $paragraph instanceof Paragraph) {
            return null;
        }

        $firstLine = [];
        $text = '';
        foreach ($paragraph->children() as $node) {
            $firstLine[] = $node;
            if ($node instanceof Newline) {
                break;
            }

            $text .= self::text($node);
        }

        if (preg_match('/\A\[!([\p{L}\p{N}_-]+)(?:\|[^\]]*)?\]([+-]?)\h*(.*)\z/su', $text, $match) !== 1) {
            return null;
        }

        foreach ($firstLine as $node) {
            $node->detach();
        }

        if ($paragraph->firstChild() === null) {
            $paragraph->detach();
        }

        $title = trim($match[3]);

        return [
            'kind' => mb_strtolower($match[1]),
            'title' => $title === '' ? null : $title,
            'fold' => match ($match[2]) {
                '+' => 'open',
                '-' => 'closed',
                default => null,
            },
        ];
    }

    /**
     * The section a link's `#Heading`, `#Parent#Heading` or `#^block-id` points at, or null when it names none.
     *
     * @param  list<array{anchor: string, heading: string, level: int, markdown: string|null}>  $sections  In document order.
     */
    public static function sectionAnchor(string $target, array $sections): ?string
    {
        $fragment = trim(explode('#', $target, 2)[1] ?? '');
        if ($fragment === '') {
            return null;
        }

        $block = preg_match('/(?:\A|#)\^([A-Za-z0-9-]+)\z/', $fragment, $match) === 1 ? $match[1] : null;
        $decoded = rawurldecode($fragment);
        $exact = IndexStringService::fit($decoded);
        if (in_array($exact, array_column($sections, 'anchor'), true)) {
            return $exact;
        }

        $path = array_map(self::headingKey(...), explode('#', $decoded));
        $heading = $path[count($path) - 1];
        $fallback = null;
        $parents = [];

        foreach ($sections as $section) {
            if ($block !== null) {
                if (preg_match('/(?:^|\h)\^'.preg_quote($block, '/').'\h*$/m', (string) $section['markdown']) === 1) {
                    return $section['anchor'];
                }

                continue;
            }

            $parents = array_filter($parents, static fn (int $level): bool => $level < $section['level'], ARRAY_FILTER_USE_KEY);
            $parents[$section['level']] = self::headingKey($section['heading']);

            if ($heading !== '' && $parents[$section['level']] === $heading) {
                if (array_slice(array_values($parents), -count($path)) === $path) {
                    return $section['anchor'];
                }

                $fallback ??= $section['anchor'];
            }
        }

        return $fallback;
    }

    /** Hides `^block-id` markers. Call it on prose, not on fenced code. */
    public static function withoutBlockMarkers(string $markdown): string
    {
        return preg_replace('/(?:^|(?<=\S)\h+)\^[A-Za-z0-9-]+\h*$/m', '', $markdown) ?? $markdown;
    }

    private static function headingKey(string $heading): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($heading)) ?? $heading);
    }

    private static function text(Node $node): string
    {
        $text = $node instanceof StringContainerInterface ? $node->getLiteral() : '';
        foreach ($node->children() as $child) {
            $text .= self::text($child);
        }

        return $text;
    }
}
