<?php

declare(strict_types=1);

use App\Services\MysqlKeywordLexemesService;

it('encodes short words and folds Unicode into the same indexed prefixes', function (): void {
    $organisationId = 'c0d04119-6436-4bdf-b52c-77db3e32e0b0';
    $prefix = MysqlKeywordLexemesService::cohortPrefix($organisationId, 0);
    $words = MysqlKeywordLexemesService::document($organisationId, 150, 'It', 'Calibrating Kelvin_guide', 'CALIBRATING it Äpfel');

    expect(explode(' ', $words))->toBe([
        $prefix.MysqlKeywordLexemesService::token('it'),
        $prefix.MysqlKeywordLexemesService::token('calibrating'),
        $prefix.MysqlKeywordLexemesService::token('kelvin_guide'),
        $prefix.MysqlKeywordLexemesService::token('äpfel'),
    ]);
    expect(strlen(MysqlKeywordLexemesService::token('i')))->toBe(3);
    expect(MysqlKeywordLexemesService::prefixes($words))->toHaveKey(MysqlKeywordLexemesService::token('kelvin_g'));
});

it('checks literal word boundaries and nearby terms in shortlisted sections', function (): void {
    $terms = ['primary', 'calibration gauge', 'kelvin_g', 'guide', 'auge', 'control valve'];
    $matches = MysqlKeywordLexemesService::matches(
        $terms,
        'PRIMARY calibration',
        'Gauge',
        "Kelvin_guide and control,\n— valve.",
    );

    expect($matches)->toBe([0 => true, 1 => true, 2 => false, 5 => false]);
});

it('searches every full-coverage band before collecting partial matches', function (): void {
    $organisationId = 'c0d04119-6436-4bdf-b52c-77db3e32e0b0';
    $coverage = iterator_to_array(MysqlKeywordLexemesService::relevanceQueries($organisationId, ['quartz', 'reactor']));
    $single = iterator_to_array(MysqlKeywordLexemesService::relevanceQueries($organisationId, ['quartz']));
    $partials = MysqlKeywordLexemesService::partialQueries($organisationId, ['quartz', 'reactor']);

    expect($coverage)->toHaveCount(4);
    expect(array_map(fn (string $query): int => substr_count($query, '+'), $coverage))->toBe([2, 2, 2, 2]);
    expect($coverage[3])->toContain(MysqlKeywordLexemesService::cohortPrefix($organisationId, 3));
    expect($single)->toHaveCount(4);
    expect($partials)->toHaveCount(2)
        ->and(explode(' ', $partials[0]))->toHaveCount(4)
        ->and($partials[0])->not->toContain('+');
});
