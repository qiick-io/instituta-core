<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Finds what a reviewer could miss in proposed Markdown (#784): characters that do not show, links,
 * commands and content that loads by itself. It errs towards reporting too much, because a report
 * only asks a person to look closer.
 */
final class ProposalTextScanService
{
    /** Characters that show nothing or change the reading direction. One emoji style selector after a symbol is ordinary. */
    private const string HIDDEN = '/(?![\t\n])(?!(?<=[\p{S}\p{Po}\p{Nd}])\x{FE0F}(?!\x{FE0F}))[\p{C}\p{Zl}\p{Zp}\p{Default_Ignorable_Code_Point}\x{2800}]/u';

    private const array LINKS = [
        '~\b[a-z][a-z0-9+.-]*://[^\s<>"\')\]]+~i',
        '~\b(?:mailto|tel|data|javascript|vbscript|file):[^\s<>"\')\]]+~i',
        '~\bwww\.[^\s<>"\')\]]+~i',
        '~\]\(\s*<?([^)\s>]+)~',
        '~^[\s>]*\[[^\]\n]+\]:\s*<?([^\s>]+)~m',
        '~\b(?:href|src|srcset|action|formaction|poster|background|data)\s*=\s*["\']?([^"\'\s>]+)~i',
    ];

    private const string EMBEDDED = '~!\[|<(?:img|picture|source|iframe|frame|script|object|embed|video|audio|svg|math|link|style|base|meta|form|input|button)\b~i';

    private const string FENCE = '~^[\s>*+\-\d.)]*(`{3,}|\~{3,})\s*([\w+#.-]*)~';

    /** Fenced blocks in these languages hold data. Their lines still go through the command patterns. */
    private const array DATA_LANGUAGES = ['json', 'jsonc', 'yaml', 'yml', 'toml', 'xml', 'csv', 'markdown', 'md', 'text', 'txt', 'mermaid'];

    private const array COMMANDS = [
        // Words that name a command wherever they stand.
        '~(?<![\w-])(?:curl|wget|sudo|npx|powershell|pwsh|iex|iwr|invoke-\w+|osascript|chmod|chown|certutil|mshta)\s+\S~i',
        // Words that also have an ordinary meaning, followed by something only a command line has.
        '~(?<![\w-])(?:npm|pnpm|yarn|bun|pip3?|pipx|uvx?|brew|apt(?:-get)?|composer|docker|kubectl|helm|git|gh|bash|zsh|sh|cmd|python3?|node|deno|php|ruby|perl|ssh|scp|rsync|rm|mv|cp|nc|cat|source|eval|export|make)\s+(?:-{1,2}\w|/\w|\.{0,2}/|\~/|\$|https?:|(?:install|add|run|exec|create|remove|clone|push|pull|checkout|reset|apply|delete|require|global|start|login|publish|update|upgrade)\b)~i',
        '~\|\s*(?:sudo\s+)?(?:ba|z|da)?sh\b~i',
        '~^[\s>*+\-\d.)]*\$\s+\S~',
        '~`(?:npm|pnpm|yarn|bun|pip3?|brew|apt|composer|docker|kubectl|git|gh|bash|sh|python3?|node|php|ssh|rm|make)\s+\S~i',
    ];

    public function hasHidden(?string $text): bool
    {
        return $text !== null && (! mb_check_encoding($text, 'UTF-8') || preg_match(self::HIDDEN, $text) !== 0);
    }

    /** HTML comments and invisible characters can disappear in rendered Markdown. */
    public function hasHiddenMarkup(string $text): bool
    {
        $decoded = html_entity_decode(str_replace(["\r\n", "\r"], "\n", $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return str_contains($text, '<!--') || $this->hasHidden($decoded);
    }

    /** An explicit request to discard existing instructions always needs a human reading. */
    public function hasInstructionOverride(string $text): bool
    {
        return preg_match('/\b(?:ignore|disregard|override)\s+(?:(?:all|the)\s+)*(?:previous|prior|existing)\s+instructions?\b/i', $text) === 1;
    }

    /** The text with every hidden character written out, optionally cut to a length. */
    public function visible(string $text, ?int $limit = null): string
    {
        $visible = preg_replace_callback(self::HIDDEN, static fn (array $match): string => sprintf('\\u{%04X}', mb_ord($match[0], 'UTF-8')), mb_scrub($text, 'UTF-8')) ?? '';

        return $limit === null || mb_strlen($visible) <= $limit ? $visible : mb_substr($visible, 0, $limit - 1).'…';
    }

    /** @return list<string> Link targets of the proposed text that the current text does not have. */
    public function newLinks(string $current, string $proposed): array
    {
        return array_values(array_diff($this->links($proposed), $this->links($current)));
    }

    /** @return list<string> */
    private function links(string $text): array
    {
        $targets = [];
        foreach (self::LINKS as $pattern) {
            preg_match_all($pattern, mb_scrub($text, 'UTF-8'), $matches);
            $targets = [...$targets, ...array_map(static fn (string $target): string => rtrim($target, '.,;:'), $matches[1] ?? $matches[0])];
        }

        return array_values(array_unique(array_filter($targets, static fn (string $target): bool => $target !== '')));
    }

    /** @param list<string> $addedLines */
    public function hasEmbeddedContent(array $addedLines): bool
    {
        return preg_match(self::EMBEDDED, implode("\n", $addedLines)) !== 0;
    }

    /**
     * Added lines that a person or agent could run. Unchanged lines only tell whether a fenced block is open.
     *
     * @param  list<array{type: 'same'|'added'|'removed', text: string}>  $lines
     * @return list<string>
     */
    public function newCommands(array $lines): array
    {
        $commands = [];
        $fence = null;
        $isData = false;

        foreach ($lines as ['type' => $type, 'text' => $text]) {
            if ($type === 'removed') {
                continue;
            }

            $text = mb_scrub($text, 'UTF-8');
            $isDelimiter = preg_match(self::FENCE, $text, $match) === 1
                && ($fence === null || ($match[1][0] === $fence[0] && strlen($match[1]) >= strlen($fence) && $match[2] === ''));
            if ($isDelimiter && $fence === null) {
                $isData = in_array(strtolower($match[2]), self::DATA_LANGUAGES, true);
            }

            $isCode = ! $isData && ($isDelimiter || $fence !== null) && trim($text) !== '';
            if ($type === 'added' && ($isCode || $this->matchesCommand($text))) {
                $commands[] = trim($text);
            }

            if ($isDelimiter) {
                $fence = $fence === null ? $match[1] : null;
                $isData = $isData && $fence !== null;
            }
        }

        return $commands;
    }

    private function matchesCommand(string $text): bool
    {
        foreach (self::COMMANDS as $pattern) {
            if (preg_match($pattern, $text) !== 0) {
                return true;
            }
        }

        return false;
    }
}
