<?php

declare(strict_types=1);

use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\ReviewDecisionEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Models\Proposal;
use App\Models\ReviewDecisionSet;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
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

/** Simulate a stop after the database executed its first ALTER and before the migration finished. */
function interruptReviewDecisionMigration(Migration $migration): void
{
    $shouldInterrupt = true;
    DB::listen(static function (QueryExecuted $query) use (&$shouldInterrupt): void {
        if ($shouldInterrupt && str_starts_with(strtolower($query->sql), 'alter table ')) {
            $shouldInterrupt = false;

            throw new RuntimeException('Stopped after the first ALTER.');
        }
    });

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Stopped after the first ALTER.');
}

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
