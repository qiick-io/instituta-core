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

it('matches required words across all bands with one full-text probe', function (): void {
    $organisationId = 'c0d04119-6436-4bdf-b52c-77db3e32e0b0';
    $partials = MysqlKeywordLexemesService::partialQueries($organisationId, ['quartz', 'reactor']);
    $coverage = MysqlKeywordLexemesService::fullCoverageQuery($partials);
    expect($coverage)->toBe('+('.$partials[0].') +('.$partials[1].')')
        ->and($coverage)->toContain(MysqlKeywordLexemesService::cohortPrefix($organisationId, 3));
    expect($partials)->toHaveCount(2)
        ->and(explode(' ', $partials[0]))->toHaveCount(4)
        ->and($partials[0])->not->toContain('+');
});

it('emits optional matches one length band at a time', function (): void {
    $organisationId = 'c0d04119-6436-4bdf-b52c-77db3e32e0b0';
    $bands = iterator_to_array(MysqlKeywordLexemesService::partialBandQueries($organisationId, ['quartz', 'reactor']));
    $prefixes = array_map(MysqlKeywordLexemesService::token(...), ['quartz', 'reactor']);

    expect($bands)->toHaveCount(4);
    foreach ($bands as $band => $query) {
        $cohort = MysqlKeywordLexemesService::cohortPrefix($organisationId, $band);
        expect(explode(' ', $query))->toBe([$cohort.$prefixes[0].'*', $cohort.$prefixes[1].'*']);
    }
});

it('probes both inflections inside the same word group', function (): void {
    $organisationId = 'c0d04119-6436-4bdf-b52c-77db3e32e0b0';
    $queries = MysqlKeywordLexemesService::partialQueries($organisationId, ['retry', 'webhook']);
    $cohort = MysqlKeywordLexemesService::cohortPrefix($organisationId, 0);

    expect($queries)->toHaveCount(2)
        ->and(explode(' ', $queries[0]))->toHaveCount(8)->toContain(
            $cohort.MysqlKeywordLexemesService::token('retry').'*',
            $cohort.MysqlKeywordLexemesService::token('retries').'*',
        );
});
