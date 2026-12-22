<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\SearchQueryData;

/**
 * Ranks the authorized shortlist with scoped inverse document frequency and phrase coverage.
 *
 * @phpstan-type Candidate array{section_id: string, item_id: string, snippet: string, tokens: int, matches: array<int, bool>}
 */
final class MysqlKeywordRankingService
{
    /**
     * @param  non-empty-list<string>  $terms
     * @param  list<Candidate>  $candidates
     * @param  array<string, array<string, int>>  $completeGroups
     * @return list<array{section_id: string, item_id: string, snippet: string, score: float, keyword_matches: int}>
     */
    public function rank(array $terms, int $wordCount, array $candidates, array $completeGroups): array
    {
        $frequencies = array_fill(0, count($terms), 0);
        $indexedTerms = [];

        for ($position = 0; $position < $wordCount; $position++) {
            // Separate prefix counts overlap when a section contains both inflections.
            if (count(SearchQueryData::prefixVariants($terms[$position])) === 1
                && MysqlKeywordLexemesService::hasCompleteToken($terms[$position])) {
                $token = MysqlKeywordLexemesService::token($terms[$position]);
                $indexedTerms[$position] = $token;

                foreach ($completeGroups as $indexedFrequencies) {
                    $frequencies[$position] += $indexedFrequencies[$token] ?? 0;
                }
            }
        }

        foreach ($candidates as $candidate) {
            foreach (array_keys($candidate['matches']) as $position) {
                if (! isset($completeGroups[$candidate['item_id']], $indexedTerms[$position])) {
                    $frequencies[$position]++;
                }
            }
        }

        $documents = count($candidates);
        $matches = [];

        foreach ($candidates as $candidate) {
            if ($candidate['matches'] === []) {
                continue;
            }

            $matches[] = [
                'section_id' => $candidate['section_id'],
                'item_id' => $candidate['item_id'],
                'snippet' => $candidate['snippet'],
                'score' => SearchQueryData::scopedScore($candidate['matches'], $frequencies, $documents, $candidate['tokens']),
                'keyword_matches' => SearchQueryData::matchedWords($candidate['matches'], $wordCount),
            ];
        }

        usort($matches, static fn (array $left, array $right): int => $right['score'] <=> $left['score']
            ?: strcmp($left['section_id'], $right['section_id']));

        return $matches;
    }
}
