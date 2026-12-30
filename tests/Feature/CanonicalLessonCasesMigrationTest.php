<?php

declare(strict_types=1);

use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Source;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\LessonEvidenceFixture;

// MySQL does not roll back DDL with the test transaction.
afterEach(fn () => migrateAgainAfterwards());

it('finishes the canonical lesson case migration after an interrupted run', function (): void {
    // MySQL commits each ALTER on its own, so a stopped run leaves only the first changes behind.
    Schema::table('proposals', fn (Blueprint $table) => $table->dropIndex('proposals_canonical_drafts'));
    Schema::table('agent_lesson_submissions', fn (Blueprint $table) => $table->dropColumn('case_result'));

    (require database_path('migrations/2026_12_27_100000_add_canonical_lesson_cases.php'))->up();

    expect(Schema::hasIndex('proposals', 'proposals_canonical_drafts'))->toBeTrue()
        ->and(Schema::hasIndex('proposals', ['canonical_proposal_id']))->toBeTrue()
        ->and(Schema::hasColumn('agent_lesson_submissions', 'case_result'))->toBeTrue();
});

it('completes populated tables left by an interrupted create migration and keeps their rows', function (): void {
    $source = Source::factory()->create();
    $revision = LessonEvidenceFixture::create($source)['revision_id'];
    $wordless = LessonEvidenceFixture::create($source, 'tasks/wordless.md')['revision_id'];
    $key = ApiKey::factory()->create(['organisation_id' => Organisation::factory()->create()->id]);
    // An interrupted MySQL run commits the CREATE TABLE, then stops before its keys, indexes and foreign keys.
    Schema::drop('revision_search_marks');
    Schema::drop('revision_search_terms');
    Schema::drop('agent_lesson_draft_buckets');
    Schema::create('revision_search_terms', function (Blueprint $table): void {
        $table->string('term', 64);
        $table->uuid('item_revision_id');
    });
    Schema::create('revision_search_marks', fn (Blueprint $table) => $table->uuid('item_revision_id'));
    Schema::create('agent_lesson_draft_buckets', function (Blueprint $table): void {
        $table->uuid('organisation_id');
        $table->uuid('api_key_id');
        $table->unsignedBigInteger('credits');
        $table->unsignedBigInteger('refilled_at_ms');
    });
    // The second mark has no words, so pinned search would never scan its revision.
    DB::table('revision_search_marks')->insert([['item_revision_id' => $revision], ['item_revision_id' => $wordless]]);
    DB::table('revision_search_terms')->insert(['term' => 'teal', 'item_revision_id' => $revision]);
    DB::table('agent_lesson_draft_buckets')->insert(['organisation_id' => $key->organisation_id, 'api_key_id' => $key->id, 'credits' => 0, 'refilled_at_ms' => 1]);

    (require database_path('migrations/2026_12_27_090000_create_revision_search_terms_table.php'))->up();
    (require database_path('migrations/2026_12_27_110000_create_agent_lesson_draft_buckets.php'))->up();

    expect(DB::table('revision_search_terms')->count())->toBe(1)
        ->and(DB::table('revision_search_marks')->pluck('item_revision_id')->all())->toBe([$revision])
        ->and(DB::table('agent_lesson_draft_buckets')->value('credits'))->toBe(0);
    foreach ([
        'revision_search_terms' => ['term', 'item_revision_id'],
        'revision_search_marks' => ['item_revision_id'],
        'agent_lesson_draft_buckets' => ['organisation_id', 'api_key_id'],
    ] as $table => $primary) {
        expect(Schema::hasIndex($table, $primary, 'primary'))->toBeTrue()
            ->and(Schema::getForeignKeys($table))->not->toBeEmpty();
    }
    expect(Schema::hasIndex('revision_search_terms', ['item_revision_id']))->toBeTrue()
        ->and(Schema::hasIndex('agent_lesson_draft_buckets', ['api_key_id']))->toBeTrue()
        ->and(count(Schema::getForeignKeys('agent_lesson_draft_buckets')))->toBe(2);
});

it('stops with a clear message when a leftover table cannot be completed without losing data', function (): void {
    Schema::drop('agent_lesson_draft_buckets');
    Schema::create('agent_lesson_draft_buckets', function (Blueprint $table): void {
        $table->uuid('organisation_id')->primary();
        $table->uuid('api_key_id');
        $table->unsignedBigInteger('credits');
        $table->unsignedBigInteger('refilled_at_ms');
    });

    expect(fn () => (require database_path('migrations/2026_12_27_110000_create_agent_lesson_draft_buckets.php'))->up())
        ->toThrow(RuntimeException::class, 'Cannot complete table agent_lesson_draft_buckets left by an interrupted migration: its primary key covers other columns.');
});

it('stops when a leftover foreign key does not cascade on delete', function (): void {
    Schema::drop('agent_lesson_draft_buckets');
    Schema::create('agent_lesson_draft_buckets', function (Blueprint $table): void {
        $table->foreignUuid('organisation_id')->constrained()->cascadeOnDelete();
        // A restricting key would block deleting an API key that has a bucket.
        $table->foreignUuid('api_key_id')->index()->constrained()->restrictOnDelete();
        $table->unsignedBigInteger('credits');
        $table->unsignedBigInteger('refilled_at_ms');
        $table->primary(['organisation_id', 'api_key_id']);
    });

    expect(fn () => (require database_path('migrations/2026_12_27_110000_create_agent_lesson_draft_buckets.php'))->up())
        ->toThrow(RuntimeException::class, 'Cannot complete table agent_lesson_draft_buckets left by an interrupted migration: the foreign key on api_key_id does not cascade on delete.');
});

it('runs the proposal content hash migration again after its column was committed', function (): void {
    // The column already exists, as after an interrupted run that committed the ALTER but no ledger entry.
    (require database_path('migrations/2026_12_27_120000_add_materialised_content_hash_to_proposals.php'))->up();

    expect(Schema::hasColumn('proposals', 'materialised_content_hash'))->toBeTrue();
});
