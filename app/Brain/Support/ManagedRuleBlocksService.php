<?php

declare(strict_types=1);

namespace App\Brain\Support;

use RuntimeException;

/** Keeps repository export blocks out of the index and intact during proposal edits. */
final class ManagedRuleBlocksService
{
    private const string MARKERS = '/(*ANYCRLF)^<!-- instituta-rules:(begin(?: [^\r\n]*)?|end) -->[ \t]*(?:\r\n|[\r\n]|\z)/m';

    public static function strip(string $contents): string
    {
        return implode('', array_column(self::parts($contents), 'visible'));
    }

    /** @return list<string> Exact bytes of each managed block in repository order. */
    public static function blocks(string $contents): array
    {
        return array_values(array_filter(array_column(self::parts($contents), 'managed'), static fn (string $block): bool => $block !== ''));
    }

    /** @return list<string> Standalone marker lines, including any without a partner. */
    public static function markerLines(string $contents): array
    {
        return array_map(static fn (array $marker): string => rtrim($marker['line'], "\r\n"), self::markers($contents));
    }

    /** A managed document's base version includes the original bytes, including frontmatter. */
    public static function wholeFileHash(string $path, string $contents): ?string
    {
        return self::blocks($contents) === [] ? null : hash('sha256', $path."\n".$contents);
    }

    /** Replace a byte range of the stripped text while keeping any blocks within that range. */
    public static function replaceVisibleRange(string $contents, int $start, int $end, string $replacement): string
    {
        $result = '';
        $offset = 0;
        foreach (self::parts($contents) as ['visible' => $visible, 'managed' => $managed]) {
            $next = $offset + strlen($visible);
            if ($start < $next && $offset < $end) {
                $visible = ($offset <= $start ? substr($visible, 0, $start - $offset).$replacement : '')
                    .($end < $next ? substr($visible, $end - $offset) : '');
            }

            $result .= $visible.$managed;
            $offset = $next;
        }

        return $result;
    }

    /**
     * Match only complete pairs of standalone marker lines. Scan marker lines separately
     * so a large block or an unmatched marker never requires backtracking across its body.
     *
     * @return non-empty-list<array{visible: string, managed: string}>
     */
    private static function parts(string $contents): array
    {
        $parts = [];
        $offset = 0;
        $begin = null;
        foreach (self::markers($contents) as ['line' => $line, 'offset' => $position, 'isBegin' => $isBegin]) {
            if ($isBegin) {
                // A stale opening marker must not swallow the text before a later export.
                $begin = $position;
            } elseif ($begin !== null) {
                $end = $position + strlen($line);
                $parts[] = ['visible' => substr($contents, $offset, $begin - $offset), 'managed' => substr($contents, $begin, $end - $begin)];
                $offset = $end;
                $begin = null;
            }
        }

        $parts[] = ['visible' => substr($contents, $offset), 'managed' => ''];

        return $parts;
    }

    /** @return list<array{line: string, offset: int, isBegin: bool}> */
    private static function markers(string $contents): array
    {
        if (! str_contains($contents, '<!-- instituta-rules:')) {
            return [];
        }

        if (preg_match_all(self::MARKERS, $contents, $markers, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            throw new RuntimeException('Managed rule markers could not be read.');
        }

        return array_map(static fn (array $marker): array => [
            'line' => $marker[0][0],
            'offset' => $marker[0][1],
            'isBegin' => str_starts_with($marker[1][0], 'begin'),
        ], $markers);
    }
}
