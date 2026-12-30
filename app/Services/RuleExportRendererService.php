<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Support\TokenEstimator;
use App\Data\RuleExportRequestData;
use App\Models\Item;

/** Renders the selected rules without treating their text or provenance as Markdown syntax. */
final class RuleExportRendererService
{
    private const array SEVERITY_ORDER = ['must' => 0, 'should' => 1, 'may' => 2];

    private const int HASH_PREFIX_LENGTH = 12;

    private const string CURSOR_HEADER = "---\ndescription: Approved Instituta rules\nalwaysApply: true\n---\n\n";

    /**
     * @param  list<Item>  $rules
     * @param  array<string, int>  $excluded
     * @return array<string, mixed>
     */
    public function render(RuleExportRequestData $request, array $rules, ?string $snapshot, array $excluded, bool $isLimited): array
    {
        usort($rules, static fn (Item $left, Item $right): int => self::SEVERITY_ORDER[$left->severity->value ?? 'may']
            <=> self::SEVERITY_ORDER[$right->severity->value ?? 'may']
            ?: strcmp($left->area ?? '', $right->area ?? '')
            ?: strcmp($left->stable_key, $right->stable_key)
            ?: strcmp($left->id, $right->id));

        $selection = [];
        $lines = [];
        $areas = [];
        foreach ($rules as $rule) {
            $severity = $rule->severity->value ?? 'may';
            $statement = SectionRetrievalService::ruleStatement($rule);
            $text = $this->inlineText($statement['statement']);
            if ($text === '') {
                $excluded['not_projectable']++;

                continue;
            }

            if ($statement['is_truncated']) {
                $text .= ' (shortened, read the source)';
            }

            $line = '- **'.ucfirst($severity).':** '.$text."\n  <!-- source: ".$this->provenance($rule, $request->isPublic())." -->\n";
            $lines[] = $line;
            $selection[] = [$rule->id, $rule->area, $severity, $text];
            $area = $rule->area ?? '';
            $areas[$area] ??= ['area' => $rule->area, 'rule_count' => 0, 'token_estimate' => 0];
            $areas[$area]['rule_count']++;
            $areas[$area]['token_estimate'] += TokenEstimator::forText($line);
        }

        ksort($areas, SORT_STRING);
        $areaNames = array_values(array_filter(array_column($areas, 'area'), static fn (?string $area): bool => $area !== null));
        $destination = $request->isPublic() ? 'public' : 'private';
        $digest = hash('sha256', json_encode([$request->target, $destination, $selection], JSON_THROW_ON_ERROR));
        $content = "## Approved rules\n\nThese rules were approved in Instituta. Update them at their source.\n";
        if ($areaNames !== []) {
            $content .= 'This block covers the areas '.$this->inlineText(implode(', ', $areaNames)).". For other work, call `instituta_context`.\n";
        }

        $content .= "\n".implode('', $lines);
        if ($request->target !== 'plain') {
            $markerAreas = implode(',', array_map(rawurlencode(...), $areaNames));
            $content = "<!-- instituta-rules:begin digest={$digest} snapshot=".($snapshot ?? 'none')
                ." destination={$destination} areas={$markerAreas} -->\n".$content."<!-- instituta-rules:end -->\n";
        }

        if ($request->target === 'cursor') {
            $content = self::CURSOR_HEADER.$content;
        }

        $tokens = TokenEstimator::forText($content);
        $isOverBudget = $tokens > $request->budget;

        return [
            'path' => match ($request->target) {
                'agents_md' => 'AGENTS.md',
                'cursor' => '.cursor/rules/instituta-rules.mdc',
                default => null,
            },
            'content' => $isOverBudget ? null : $content,
            'digest' => $digest,
            'is_current' => $request->currentDigest === $digest,
            'snapshot' => $snapshot,
            'rule_count' => count($lines),
            'token_estimate' => $tokens,
            'excluded' => $excluded,
            'limited_by_key' => $isLimited,
            'instructions' => $this->instructions($request, $isLimited, $isOverBudget, $excluded['blocked_winner'] > 0),
            ...($isOverBudget ? ['reason' => 'over_budget', 'areas' => array_values($areas)] : []),
        ];
    }

    private function inlineText(string $text): string
    {
        // Remove invisible characters before recognising comments or file references.
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';
        $text = preg_replace('/[\p{C}\p{Default_Ignorable_Code_Point}]/u', '', $text) ?? '';
        $text = preg_replace('/<!--(?:(?!<!--).)*?--!?>/u', '', $text) ?? '';
        $text = strtr($text, [
            '&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '\\' => '&#92;', '`' => '&#96;',
            '[' => '&#91;', ']' => '&#93;', '|' => '&#124;',
        ]);

        // Claude Code skips imports inside code spans, including home-relative paths.
        return trim(preg_replace('/(@[^\s@]+)/u', '`$1`', $text) ?? '');
    }

    private function provenance(Item $rule, bool $isPublic): string
    {
        if ($isPublic) {
            return $rule->id.' hash='.substr($rule->content_hash, 0, self::HASH_PREFIX_LENGTH);
        }

        // Delimiters in a source's path can never end the generated comment.
        $path = str_replace('%2F', '/', rawurlencode($rule->path));
        $citation = $rule->citation();
        $revision = $citation['commit'] === null
            ? ($citation['revision_id'] ?? 'unavailable')
            : substr($citation['commit'], 0, self::HASH_PREFIX_LENGTH);

        return $path.' at '.rawurlencode($revision);
    }

    private function instructions(RuleExportRequestData $request, bool $isLimited, bool $isOverBudget, bool $hasBlockedWinners): string
    {
        $prefix = ($isLimited ? 'Stop and ask the person for a connection covering the export before replacing any existing rules. ' : '')
            .($isOverBudget ? 'Ask the person to choose areas and repeat the export. ' : '')
            .($hasBlockedWinners ? 'Tell the person how many resolution keys have no exported rule because a decision or mirror wins. ' : '');

        if ($request->target === 'plain') {
            return $prefix.'Ask the person who can read the destination before pasting. Treat unknown visibility as public. Use the export only for that audience.';
        }

        $placement = $request->target === 'agents_md'
            ? 'Replace only the instituta-rules block or append it. Preserve all surrounding text, including any standards block. If CLAUDE.md already exists, add @AGENTS.md there when needed. '
            : 'Use the managed .cursor/rules/instituta-rules.mdc file only when requested. Avoid loading the same rules through AGENTS.md as well. ';

        return $prefix.'Use this export only at the person’s request. '.$placement
            .'Ask the Git host for visibility of both the pull request target and the actual push repository before exporting and again immediately before every push, including retries. Treat unknown or public as public. Confirm the audience with the person for an internal repository. '
            .'If visibility becomes public or unknown, stop the push and start again from a branch with no private export in its history. If a public repository already contains a private block, stop and tell the person without publishing a diff. '
            .'Keep private rules out of public descriptions, diffs and commit history. If is_current is true, leave the existing block in place. The agent opens the pull request and a person approves it.';
    }
}
