<?php

declare(strict_types=1);

namespace App\Brain\Scanners;

use App\Brain\Support\MarkdownStructureParser;

/** Identifies indexed text a reader may miss when viewing rendered Markdown. */
final class HiddenMarkupScanner
{
    /** A single emoji presentation selector after a symbol is ordinary display text. */
    private const string INVISIBLE = '/(?![\t\r\n])(?!(?<=[\p{S}\p{Po}\p{Nd}])\x{FE0F}(?!\x{FE0F}))[\p{C}\p{Zl}\p{Zp}\p{Default_Ignorable_Code_Point}\x{2800}]/u';

    public static function hasHiddenMarkup(string $text): bool
    {
        // Generated markers that carry no freetext are rendered as provenance by the reading view.
        $text = str_replace([
            '<!-- qiick-standards:begin -->',
            '<!-- qiick-standards:begin. Generated from qiick-io/app-ui standards: do not edit inside this block, run the sync (see qiick-standards.json). -->',
            '<!-- qiick-standards:end -->',
            '<!-- Generated from the canonical rule. -->',
        ], '', $text);

        return str_contains($text, '<!--')
            || preg_match(self::INVISIBLE, html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')) !== 0
            || ((str_contains($text, ']:') || str_contains($text, '](')) && (new MarkdownStructureParser)->hasHiddenLinks($text));
    }
}
