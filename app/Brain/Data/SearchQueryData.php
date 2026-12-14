<?php

declare(strict_types=1);

namespace App\Brain\Data;

/** Literal wildcard prefixes shared by the keyword engines and historical search. */
final readonly class SearchQueryData
{
    /** Beyond this length, body matches need more evidence to outrank a short section. */
    public const int BODY_LENGTH_PIVOT = 350;

    public const float HEADING_WEIGHT = 1.25;

    private const array COMMON_WORDS = [
        'a', 'an', 'and', 'are', 'as', 'at', 'be', 'by', 'can', 'do', 'does', 'for', 'from', 'had', 'has', 'have',
        'how', 'i', 'in', 'is', 'it', 'may', 'of', 'on', 'or', 'our', 'should', 'that', 'the', 'their', 'them',
        'this', 'to', 'was', 'we', 'what', 'when', 'where', 'which', 'who', 'will', 'with', 'you', 'your',
    ];

    /** @return list<string> */
    public static function terms(string $query, bool $isUnderscorePartOfWord = false): array
    {
        $word = $isUnderscorePartOfWord ? '/[\p{L}\p{N}_]+/u' : '/[\p{L}\p{N}]+/u';
        preg_match_all($word, mb_strtolower($query), $matches);

        $terms = array_values(array_unique($matches[0]));
        $distinctive = array_values(array_diff($terms, self::COMMON_WORDS));

        return $distinctive === [] ? $terms : $distinctive;
    }

    /** Match prefixes at word boundaries without rewarding repeated mentions in long records.
     *
     * @param  list<string>  $terms
     */
    public static function score(array $terms, string $title, string $heading, string $body, int $tokens): float
    {
        $title = mb_strtolower($title);
        $heading = mb_strtolower($heading);
        $body = mb_strtolower($body);
        $score = 0.0;
        $lengthPenalty = max(1.0, $tokens / self::BODY_LENGTH_PIVOT) ** 2;

        foreach ($terms as $term) {
            $prefix = '/(?<![\p{L}\p{N}])'.preg_quote($term, '/').'/u';
            $score += preg_match($prefix, $title) + self::HEADING_WEIGHT * preg_match($prefix, $heading)
                + preg_match($prefix, $body) / $lengthPenalty;
        }

        return $score;
    }
}
