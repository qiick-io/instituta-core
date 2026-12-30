<?php

declare(strict_types=1);

use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\ReviewDecisionEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Models\AgentSession;
use App\Models\GapReport;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\ReviewDecisionSet;
use App\Models\Source;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $proposal = Proposal::factory()->create();
    $this->set = ReviewDecisionSet::query()->forceCreate([
        'organisation_id' => $proposal->organisation_id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $proposal->organisation_id,
        'user_id' => User::factory()->create()->id,
        'state' => ReviewDecisionSetStateEnum::Waiting,
        'entries_count' => 1,
        'expires_at' => now()->addMinutes(ReviewDecisionSet::LIFETIME_MINUTES),
    ]);
    $this->entry = $this->set->entries()->forceCreate([
        'organisation_id' => $proposal->organisation_id,
        'proposal_id' => $proposal->id,
        'position' => 0,
        'decision' => ReviewDecisionEnum::Approve,
        'digest' => str_repeat('a', 64),
    ]);
});

// MySQL does not roll back DDL with the test transaction.
afterEach(fn () => migrateAgainAfterwards());

/** Simulate a stop after a committed ALTER, optionally targeting one table. */
function interruptReviewDecisionMigration(Migration $migration, ?string $table = null): void
{
    $shouldInterrupt = true;
    $alterPrefix = 'alter table '.($table === null ? '' : $table.' ');
    DB::listen(static function (QueryExecuted $query) use (&$shouldInterrupt, $alterPrefix): void {
        $statement = str_replace(['`', '"'], '', strtolower($query->sql));

        if ($shouldInterrupt && str_starts_with($statement, $alterPrefix)) {
            $shouldInterrupt = false;

            throw new RuntimeException('Stopped after the first ALTER.');
        }
    });

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Stopped after the first ALTER.');
}

it('rolls back and resumes the review preparation migration without touching a waiting set', function (): void {
    $migration = require database_path('migrations/2026_12_30_100000_add_preparation_to_review_decision_sets.php');
    $migration->down();
    interruptReviewDecisionMigration($migration, 'review_decision_sets');

    expect(Schema::hasColumn('review_decision_sets', 'preparation_position'))->toBeTrue()
        ->and(Schema::hasColumn('review_decision_sets', 'preparation_refusals'))->toBeFalse();

    $migration->up();
    expect(Schema::hasColumn('review_decision_sets', 'preparation_refusals'))->toBeTrue()
        ->and($this->set->fresh()->isWaiting())->toBeTrue()
        ->and($this->set->entries()->sole()->id)->toBe($this->entry->id);
});

it('resumes the confirmation migration after the column was added', function (): void {
    $migration = require database_path('migrations/2026_12_29_120000_add_confirmation_to_review_decision_sets.php');
    $migration->down();
    interruptReviewDecisionMigration($migration);

    expect(Schema::hasColumn('review_decision_sets', 'confirmation'))->toBeTrue()
        ->and(Schema::hasIndex('review_decision_sets', ['state', 'updated_at']))->toBeFalse();
    $selection = [$this->entry->id => null];
    $this->set->forceFill(['confirmation' => $selection])->save();

    $migration->up();
    expect(Schema::hasIndex('review_decision_sets', ['state', 'updated_at']))->toBeTrue();

    $migration->up();
    expect($this->set->fresh()->confirmation)->toBe($selection);
});

it('resumes the processing attempts migration after the counter was added', function (): void {
    $migration = require database_path('migrations/2026_12_29_130000_add_processing_attempts_to_review_decision_entries.php');
    $migration->down();
    interruptReviewDecisionMigration($migration);

    expect(Schema::hasColumn('review_decision_entries', 'processing_started_at'))->toBeFalse()
        ->and($this->entry->fresh()->processing_attempts)->toBe(0);
    $this->entry->forceFill(['processing_attempts' => 2])->save();

    $migration->up();
    expect(Schema::hasColumn('review_decision_entries', 'processing_started_at'))->toBeTrue();

    $migration->up();
    expect($this->entry->fresh()->processing_attempts)->toBe(2)
        ->and($this->entry->fresh()->processing_started_at)->toBeNull();
});

it('replays the follow-up case migration after its column was added', function (): void {
    $migration = require database_path('migrations/2026_12_29_120000_add_agent_lesson_follow_up_cases.php');
    $migration->down();
    interruptReviewDecisionMigration($migration);

    $migration->up();

    expect(Schema::hasColumn('agent_lesson_occurrences', 'is_follow_up'))->toBeTrue();
});

it('resumes the bulk gap migration after the source column was added', function (): void {
    $migration = require database_path('migrations/2026_12_29_210000_add_bulk_gap_resolutions.php');
    $principal = Principal::factory()->create(['organisation_id' => $this->set->organisation_id]);
    $source = Source::factory()->create(['organisation_id' => $principal->organisation_id]);
    $resolution = ['answer' => 'Record the upgrade steps.'];
    $gap = GapReport::query()->create([
        'organisation_id' => $principal->organisation_id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $principal->organisation_id,
        'kind' => GapReportKindEnum::Missing,
        'summary' => 'Missing upgrade steps',
        'reported_by_principal_id' => $principal->id,
    ]);
    $gap->forceFill(['resolution' => $resolution])->save();

    Schema::table('gap_reports', function (Blueprint $table): void {
        $table->dropIndex(['resolution_source_id']);
        $table->dropColumn('resolution_source_id');
    });
    interruptReviewDecisionMigration($migration, 'gap_reports');
    $gap->forceFill(['resolution_source_id' => $source->id])->save();

    expect(Schema::hasColumn('gap_reports', 'resolution_source_id'))->toBeTrue()
        ->and(Schema::hasIndex('gap_reports', 'gap_reports_resolution_source_id_index'))->toBeFalse();

    $migration->up();
    expect(Schema::hasIndex('gap_reports', 'gap_reports_resolution_source_id_index'))->toBeTrue();

    $migration->up();
    expect($gap->fresh()->resolution_source_id)->toBe($source->id)
        ->and($gap->fresh()->resolution)->toBe($resolution)
        ->and($this->set->fresh()->entries_count)->toBe(1);
});

it('restores a missing gap index when the bulk gap migration is already recorded', function (): void {
    $repair = '2026_12_30_090000_add_missing_gap_resolution_source_index';
    $bulkGapMigration = '2026_12_29_210000_add_bulk_gap_resolutions';
    Schema::table('gap_reports', function (Blueprint $table): void {
        $table->dropIndex(['resolution_source_id']);
    });
    DB::table('migrations')->where('migration', $repair)->delete();

    expect(DB::table('migrations')->where('migration', $bulkGapMigration)->exists())->toBeTrue()
        ->and(Schema::hasIndex('gap_reports', 'gap_reports_resolution_source_id_index'))->toBeFalse();

    $path = "database/migrations/{$repair}.php";
    $this->artisan('migrate', ['--path' => $path])->assertSuccessful();

    expect(DB::table('migrations')->where('migration', $repair)->exists())->toBeTrue()
        ->and(Schema::hasIndex('gap_reports', 'gap_reports_resolution_source_id_index'))->toBeTrue();

    $migration = require base_path($path);
    $migration->up();
    $migration->down();

    expect(Schema::hasIndex('gap_reports', 'gap_reports_resolution_source_id_index'))->toBeTrue();
});

it('resumes session context defaults after the product column was added', function (bool $hasForeignKey): void {
    $migration = require database_path('migrations/2026_12_30_080000_add_context_defaults_to_agent_sessions.php');
    $session = AgentSession::factory()->create();
    $product = Product::factory()->create();
    $migration->down();
    interruptReviewDecisionMigration($migration);

    expect(Schema::hasColumn('agent_sessions', 'context_product_id'))->toBeTrue()
        ->and(Schema::hasColumn('agent_sessions', 'context_activity_type'))->toBeFalse()
        ->and(Schema::hasIndex('agent_sessions', 'agent_sessions_context_product_id_index'))->toBeFalse()
        ->and(Schema::hasForeignKey('agent_sessions', ['context_product_id']))->toBeFalse();

    if ($hasForeignKey) {
        Schema::table('agent_sessions', function (Blueprint $table): void {
            $table->foreign('context_product_id')->references('id')->on('products')->nullOnDelete();
        });
    }

    $session->update(['context_product_id' => $product->id]);
    $migration->up();

    expect(Schema::hasColumn('agent_sessions', 'context_activity_type'))->toBeTrue()
        ->and(Schema::hasIndex('agent_sessions', 'agent_sessions_context_product_id_index'))->toBeTrue()
        ->and(Schema::hasForeignKey('agent_sessions', ['context_product_id']))->toBeTrue();

    $session->update(['context_activity_type' => 'coding']);
    $migration->up();

    expect($session->fresh()->context_product_id)->toBe($product->id)
        ->and($session->fresh()->context_activity_type)->toBe('coding');

    $product->delete();

    expect($session->fresh()->context_product_id)->toBeNull();
})->with([
    'column only' => false,
    'foreign key committed before the index' => true,
]);
