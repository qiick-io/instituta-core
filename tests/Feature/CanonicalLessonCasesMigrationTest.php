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
