<?php

declare(strict_types=1);

namespace App\Brain\Data;

/** Literal wildcard prefixes shared by the keyword engines and historical search. */
final readonly class SearchQueryData
{
    /** Beyond this length, body matches need more evidence to outrank a short section. */
    public const int BODY_LENGTH_PIVOT = 350;

    public const float HEADING_WEIGHT = 1.25;

    /** Keep natural-language requests within one bounded set of keyword probes. */
    private const int MAX_TERMS = 32;

    private const int MAX_PHRASES = 16;

    private const array COMMON_WORDS = [
        'a', 'about', 'also', 'an', 'and', 'are', 'as', 'at', 'be', 'by', 'can', 'could', 'did', 'do', 'does',
        'each', 'else', 'enough', 'for', 'from', 'get', 'go', 'had', 'has', 'have', 'here', 'how', 'i', 'in',
        'including', 'is', 'it', 'its', 'just', 'may', 'me', 'my', 'need', 'now', 'of', 'on', 'once', 'or', 'our', 'own',
        'please', 'should', 'something', 'that', 'the', 'their', 'them', 'then', 'there', 'this', 'to', 'too',
        'use', 'want', 'was', 'we', 'were', 'what', 'when', 'where', 'which', 'who', 'will', 'with', 'would', 'you', 'your',
    ];

    /**
     * Italian and German function words, so that they never count as a distinctive match in those languages.
     * Several are also English acronyms (AI, CI, MIT, DAS): written in capitals, they stay search terms.
     */
    private const array ITALIAN_GERMAN_FUNCTION_WORDS = [
        'agli', 'ai', 'al', 'alla', 'alle', 'che', 'ci', 'con', 'da', 'dal', 'dalla', 'dei', 'del', 'della', 'delle', 'di',
        'gli', 'il', 'la', 'le', 'lo', 'ma', 'nei', 'nel', 'nella', 'per', 'si', 'su', 'sul', 'sulla', 'un', 'una', 'uno',
        'am', 'auf', 'aus', 'bei', 'das', 'dass', 'dem', 'den', 'der', 'des', 'die', 'ein', 'eine', 'einem', 'einen', 'einer',
        'eines', 'es', 'für', 'im', 'ist', 'mit', 'nach', 'oder', 'sich', 'sie', 'über', 'und', 'vom', 'von', 'wir', 'zu', 'zum', 'zur',
    ];

    /**
     * Recall supplies additional stop words and requires a distinctive match.
     * Ordinary search can fall back to literal terms for an all-stop-word query.
     *
     * @param  list<string>|null  $additionalStopWords
     * @return list<string>
     */
    public static function terms(string $query, bool $isUnderscorePartOfWord = false, ?array $additionalStopWords = null): array
    {
        $word = $isUnderscorePartOfWord ? '/[\p{L}\p{N}_]+/u' : '/[\p{L}\p{N}]+/u';
        preg_match_all($word, $query, $matches);

        $acronyms = array_map(mb_strtolower(...), array_filter($matches[0],
            static fn (string $term): bool => mb_strlen($term) > 1 && preg_match('/\A\p{Lu}+\z/u', $term) === 1));
        $terms = array_values(array_unique(array_map(mb_strtolower(...), $matches[0])));
        $functionWords = array_diff(self::ITALIAN_GERMAN_FUNCTION_WORDS, $acronyms);
        $distinctive = array_values(array_filter(array_diff($terms, self::COMMON_WORDS, $functionWords, $additionalStopWords ?? []),
            static fn (string $term): bool => mb_strlen($term) > 1 && preg_match('/^\p{N}+$/u', $term) !== 1));

        if ($additionalStopWords !== null) {
            // Recall compares in memory, so a long task keeps all its words. The cap bounds keyword probes.
            return $distinctive;
        }

        $prefixes = array_unique(array_map(self::wordPrefix(...), $distinctive === [] ? $terms : $distinctive));

        return array_slice(array_values($prefixes), 0, self::MAX_TERMS);
    }

    /** @return list<string> */
    public static function phrases(string $query, bool $isUnderscorePartOfWord = false): array
    {
        $word = $isUnderscorePartOfWord ? '[\p{L}\p{N}_]+' : '[\p{L}\p{N}]+';
        // Terms see the original case, so an acronym such as AI or CI keeps its phrases.
        $terms = array_fill_keys(self::terms($query, $isUnderscorePartOfWord), true);
        $query = mb_strtolower($query);
        preg_match_all("/$word(?:-$word)+/u", $query, $compounds);
        $phrases = str_replace('-', ' ', $compounds[0]);

        preg_match_all("/$word/u", $query, $words);
        $words = array_map(self::wordPrefix(...), $words[0]);
        foreach (array_slice($words, 0, -1) as $position => $current) {
            $next = $words[$position + 1];
            if (isset($terms[$current], $terms[$next]) && $current !== $next) {
                $phrases[] = $current.' '.$next;
            }
        }

        return array_slice(array_values(array_unique($phrases)), 0, self::MAX_PHRASES);
    }

    /**
     * Trim common English plural and past-tense suffixes for prefix search.
     * Keep compound identifiers and words outside the English alphabet intact.
     */
    public static function wordPrefix(string $word): string
    {
        if (preg_match('/\A[a-z]{4,}\z/', $word) !== 1 || in_array($word, self::COMMON_WORDS, true)) {
            return $word;
        }

        return match (true) {
            str_ends_with($word, 'ies') && preg_match('/\A[a-z]+[b-df-hj-np-tv-z]ies\z/', $word) === 1 => substr($word, 0, -3).'y',
            strlen($word) >= 6 && preg_match('/(?:[sxz]|[cs]h)es\z/', $word) === 1 => substr($word, 0, -2),
            strlen($word) >= 5 && str_ends_with($word, 'ed') && ! str_ends_with($word, 'eed') => substr($word, 0, -2),
            preg_match('/[^siu]s\z/', $word) === 1 => substr($word, 0, -1),
            default => $word,
        };
    }

    /**
     * Keep a consonant-y word and its written plural in one query feature. The complete
     * plural prevents unrelated prefixes such as "retrieve" from matching "retries".
     *
     * @return non-empty-list<string>
     */
    public static function prefixVariants(string $term): array
    {
        return str_ends_with($term, 'y') && preg_match('/\A[a-z]+[b-df-hj-np-tv-z]y\z/', $term) === 1
            ? [$term, substr($term, 0, -1).'ies']
            : [$term];
    }

    /** @param array<int, bool> $matches */
    public static function matchedWords(array $matches, int $wordCount): int
    {
        return count(array_filter(array_keys($matches), static fn (int $position): bool => $position < $wordCount));
    }

    /**
     * @param  list<string>  $terms
     * @return array<int, bool> Matching positions with a title or heading match.
     */
    public static function matches(array $terms, string $title, string $heading, string $body): array
    {
        return self::matchNormalised($terms, self::normalise($title.' '.$heading), self::normalise($body));
    }

    /**
     * Match an already normalized topic and text, using one position per query feature.
     *
     * @param  list<string>  $terms
     * @return array<int, bool> Matching positions with a title or heading match.
     */
    public static function matchNormalised(array $terms, string $topic, string $text): array
    {
        $matches = [];
        foreach ($terms as $position => $term) {
            foreach (self::prefixVariants($term) as $variant) {
                $prefix = ' '.mb_convert_case($variant, MB_CASE_FOLD);
                if (str_contains($topic, $prefix)) {
                    $matches[$position] = true;

                    break;
                }

                if (str_contains($text, $prefix)) {
                    $matches[$position] = false;
                }
            }
        }

        return $matches;
    }

    /**
     * The distinct words matchNormalised() can match in this text, for the revision search index.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        return array_values(array_unique(preg_split('/ +/', trim(self::normalise($text)), flags: PREG_SPLIT_NO_EMPTY) ?: []));
    }

    /**
     * Word prefixes that every match of these query features starts with. A phrase matches only
     * where its first word is a whole word, so that word's prefix narrows enough.
     *
     * @param  list<string>  $terms
     * @return list<string>
     */
    public static function wordPrefixes(array $terms): array
    {
        $prefixes = [];
        foreach ($terms as $term) {
            foreach (self::prefixVariants($term) as $variant) {
                $prefixes[] = explode(' ', mb_convert_case($variant, MB_CASE_FOLD))[0];
            }
        }

        return array_values(array_unique($prefixes));
    }

    private static function normalise(string $text): string
    {
        return ' '.preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_convert_case($text, MB_CASE_FOLD));
    }

    /**
     * @param  array<int, bool>  $matches
     * @param  non-empty-array<int, int>  $frequencies
     */
    public static function scopedScore(array $matches, array $frequencies, int $documents, int $tokens): float
    {
        $strength = 0.0;
        foreach ($matches as $position => $isTopical) {
            $idf = 0.5 + log((1 + $documents) / (1 + $frequencies[$position]));
            $strength += $idf * ($isTopical ? 1.75 : 1);
        }

        return $strength * (1 + count($matches) / count($frequencies)) / max(1.0, $tokens / self::BODY_LENGTH_PIVOT);
    }
}
