<?php

declare(strict_types=1);

use App\Services\KeywordCoverageService;
use Illuminate\Support\Facades\DB;

it('reports distinct word coverage while ranking phrases as separate features', function (): void {
    if (DB::getDriverName() === 'sqlite') {
        DB::connection()->getPdo()->sqliteCreateFunction('greatest', max(...));
    }

    $row = fn (string $section, int $word, int $phrase) => DB::query()->selectRaw(
        '? AS section_id, ? AS item_id, 80 AS tokens, 1 AS term_0, ? AS term_1, ? AS term_2, 0 AS topic_0, 0 AS topic_1, 0 AS topic_2',
        [$section, 'item', $word, $phrase],
    );
    $features = $row('match-with-phrase', 1, 1)->unionAll($row('single-word-match', 0, 0));
    $ranked = app(KeywordCoverageService::class)->rank($features, 2, 3)->orderByDesc('score')->get();

    expect($ranked->pluck('section_id')->all())->toBe(['match-with-phrase', 'single-word-match'])
        ->and($ranked->pluck('keyword_matches')->map(intval(...))->all())->toBe([2, 1]);
});
