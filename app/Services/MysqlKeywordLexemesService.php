<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\SearchQueryData;

/** Encodes literal Unicode word prefixes as compact, stopword-free InnoDB tokens. */
final class MysqlKeywordLexemesService
{
    /** Each band has its own postings, in the same order used to shortlist sections. */
    public const array BAND_LIMITS = [800, 1400, 2500, PHP_INT_MAX];

    private const int COHORT_PREFIX_LENGTH = 34;

    /** The cohort prefix, word marker and hex bytes fit InnoDB's default 84-character maximum. */
    private const int MAX_LEXEME_BYTES = 24;

    public static function token(string $prefix): string
    {
        return 'w'.bin2hex(substr(mb_convert_case($prefix, MB_CASE_FOLD), 0, self::MAX_LEXEME_BYTES));
    }

    public static function cohortPrefix(string $organisationId, int $band): string
    {
        return 'g'.str_replace('-', '', $organisationId).$band;
    }

    public static function document(string $organisationId, int $tokens, string $title, string $heading, string $body): string
    {
        $band = 0;
        while ($tokens > self::BAND_LIMITS[$band]) {
            $band++;
        }

        $cohort = self::cohortPrefix($organisationId, $band);
        $words = explode(' ', trim(self::normalise($title.' '.$heading.' '.$body)));
        $words = array_filter(array_unique($words), static fn (string $word): bool => $word !== '');

        return implode(' ', array_unique(array_map(
            static fn (string $word): string => $cohort.self::token($word),
            $words,
        )));
    }

    public static function hasCompleteToken(string $term): bool
    {
        return strlen(mb_convert_case($term, MB_CASE_FOLD)) < self::MAX_LEXEME_BYTES;
    }

    /**
     * A required group matches the word in any of the organisation's length bands.
     *
     * @param  list<string>  $wordQueries
     */
    public static function fullCoverageQuery(array $wordQueries): string
    {
        return implode(' ', array_map(static fn (string $wordQuery): string => '+('.$wordQuery.')', $wordQueries));
    }

    /**
     * Probe shorter bands first so a full page can stop before wider full-text scans.
     *
     * @param  list<string>  $terms
     * @return iterable<string>
     */
    public static function partialBandQueries(string $organisationId, array $terms): iterable
    {
        $variants = array_merge(...array_map(SearchQueryData::prefixVariants(...), $terms));
        $prefixes = array_unique(array_map(self::token(...), $variants));
        foreach (array_keys(self::BAND_LIMITS) as $band) {
            $cohort = self::cohortPrefix($organisationId, $band);

            yield implode(' ', array_map(static fn (string $prefix): string => $cohort.$prefix.'*', $prefixes));
        }
    }

    /**
     * A word has one posting per section, regardless of the band's length or repetitions.
     *
     * @param  list<string>  $terms
     * @return list<string>
     */
    public static function partialQueries(string $organisationId, array $terms): array
    {
        return array_values(array_unique(array_map(static function (string $term) use ($organisationId): string {
            $prefixes = array_unique(array_map(self::token(...), SearchQueryData::prefixVariants($term)));
            $postings = [];
            foreach (array_keys(self::BAND_LIMITS) as $band) {
                $cohort = self::cohortPrefix($organisationId, $band);
                foreach ($prefixes as $prefix) {
                    $postings[] = $cohort.$prefix.'*';
                }
            }

            return implode(' ', $postings);
        }, $terms)));
    }

    /**
     * Score exact terms and nearby words in one normalized pass over each short candidate.
     * Word starts are literal spaces and underscores remain part of the word.
     *
     * @param  list<string>  $terms
     * @return array<int, bool> Matching positions and whether they appear in the topic.
     */
    public static function matches(array $terms, string $title, string $heading, string $body): array
    {
        $topic = rtrim(self::normalise($title.' '.$heading));
        $text = $topic.' '.ltrim(self::normalise($body));

        return SearchQueryData::matchNormalised($terms, $topic, $text);
    }

    private static function normalise(string $text): string
    {
        return ' '.(mb_check_encoding($text, 'ASCII')
            ? preg_replace('/[^a-z0-9_]+/', ' ', strtolower($text))
            : preg_replace('/[^\p{L}\p{N}_]+/u', ' ', mb_convert_case($text, MB_CASE_FOLD)));
    }

    /** @return array<string, true> Deduplicate prefixes within a section before counting documents. */
    public static function prefixes(string $words): array
    {
        $prefixes = [];

        foreach (explode(' ', $words) as $cohortToken) {
            $token = substr($cohortToken, self::COHORT_PREFIX_LENGTH);
            for ($length = 3; $length <= strlen($token); $length += 2) {
                $prefixes[substr($token, 0, $length)] = true;
            }
        }

        return $prefixes;
    }
}
