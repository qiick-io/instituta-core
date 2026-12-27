<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

it('finishes the canonical lesson case migration after an interrupted run', function (): void {
    // MySQL commits each ALTER on its own, so a stopped run leaves only the first changes behind.
    Schema::table('proposals', fn (Blueprint $table) => $table->dropIndex('proposals_canonical_drafts'));
    Schema::table('agent_lesson_submissions', fn (Blueprint $table) => $table->dropColumn('case_result'));

    (require database_path('migrations/2026_12_27_100000_add_canonical_lesson_cases.php'))->up();

    expect(Schema::hasIndex('proposals', 'proposals_canonical_drafts'))->toBeTrue()
        ->and(Schema::hasIndex('proposals', ['canonical_proposal_id']))->toBeTrue()
        ->and(Schema::hasColumn('agent_lesson_submissions', 'case_result'))->toBeTrue();
});

it('rebuilds the tables of the new create migrations after an interrupted run', function (string $migration, array $tables): void {
    // An interrupted MySQL run can leave a table created without its keys, indexes or foreign keys.
    foreach ($tables as $table) {
        Schema::drop($table);
    }
    Schema::create($tables[0], fn (Blueprint $table) => $table->uuid('item_revision_id'));

    (require database_path("migrations/{$migration}.php"))->up();

    foreach ($tables as $table) {
        expect(Schema::getForeignKeys($table))->not->toBeEmpty();
    }
    expect(Schema::getIndexes($tables[0]))->not->toBeEmpty();
})->with([
    'revision search' => ['2026_12_27_090000_create_revision_search_terms_table', ['revision_search_terms', 'revision_search_marks']],
    'draft buckets' => ['2026_12_27_110000_create_agent_lesson_draft_buckets', ['agent_lesson_draft_buckets']],
]);
