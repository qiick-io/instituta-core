<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\SearchQueryData;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Computes inverse document frequency from features produced inside the authorized scope. */
final class KeywordCoverageService
{
    /** Rank one row per eligible section. Each term has a presence flag and a topical flag. */
    public function rank(Builder $features, int $wordCount, int $termCount): Builder
    {
        $covered = [];
        $weighted = [];
        for ($position = 0; $position < $termCount; $position++) {
            $match = 'term_'.$position;
            $topic = 'topic_'.$position;
            $covered[] = $match;
            $weighted[] = "$match * (1.0 + 0.75 * $topic) * (0.5 + ln((1.0 + count(*) OVER eligible_sections) / (1.0 + sum($match) OVER eligible_sections)))";
        }

        $coverage = implode(' + ', $covered);
        $wordCoverage = implode(' + ', array_slice($covered, 0, $wordCount));
        $strength = implode(' + ', $weighted);
        $lengthPivot = SearchQueryData::BODY_LENGTH_PIVOT;

        $featuresSql = $features->toSql();
        // MySQL shares one named window across aggregates. Materializing features keeps it from
        // repeating the text probes when their flags are used for both frequency and scoring.
        $rankedSql = <<<SQL
            SELECT /*+ NO_MERGE(keyword_features) */ section_id, item_id, ($wordCoverage) AS keyword_matches,
                ($strength) * (1.0 + ($coverage) / {$termCount}.0) / greatest(1.0, tokens / {$lengthPivot}.0) AS score
            FROM ($featuresSql) AS keyword_features
            WINDOW eligible_sections AS ()
            SQL;

        return DB::query()->useWritePdo()->fromSub($rankedSql, 'keyword_relevance')
            ->addBinding($features->getBindings(), 'from');
    }
}
