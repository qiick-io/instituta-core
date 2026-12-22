<?php

declare(strict_types=1);

use App\Services\MysqlKeywordLexemesService;
use App\Services\MysqlKeywordRankingService;

it('counts complete item groups once and keeps partial item and phrase counts within the shortlist', function (): void {
    $section = fn (string $sectionId, string $itemId, array $matches): array => [
        'section_id' => $sectionId, 'item_id' => $itemId, 'snippet' => 'Snippet', 'tokens' => 80, 'matches' => $matches,
    ];
    $completeGroup = [
        MysqlKeywordLexemesService::token('quartz') => 2,
        MysqlKeywordLexemesService::token('reactor') => 1,
    ];

    $results = app(MysqlKeywordRankingService::class)->rank(
        ['quartz', 'reactor', 'quartz reactor'],
        2,
        [
            $section('quartz-only', 'complete', [0 => false]),
            $section('both', 'complete', [0 => false, 1 => false, 2 => false]),
            $section('topical', 'partial', [1 => true]),
            $section('no-match', 'partial', []),
        ],
        ['complete' => $completeGroup],
    );

    $common = 0.5 + log(5 / 3);
    $phrase = 0.5 + log(5 / 2);
    expect(array_column($results, 'section_id'))->toBe(['both', 'topical', 'quartz-only']);
    expect(array_column($results, 'keyword_matches'))->toBe([2, 1, 1]);
    expect($results[0]['score'])->toEqualWithDelta((2 * $common + $phrase) * 2, 0.000001);
    expect($results[1]['score'])->toEqualWithDelta($common * 1.75 * 4 / 3, 0.000001);
    expect($results[2]['score'])->toEqualWithDelta($common * 4 / 3, 0.000001);
});
