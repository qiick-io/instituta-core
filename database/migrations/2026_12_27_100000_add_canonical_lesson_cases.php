<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table): void {
            // Keep the alias closed even if erasure removes its canonical proposal.
            $table->uuid('canonical_proposal_id')->nullable()->index();
            $table->string('lesson_case_result', 24)->nullable();
            $table->index(['organisation_id', 'source_id', 'status', 'canonical_proposal_id'], 'proposals_canonical_drafts');
        });
        Schema::table('agent_lessons', function (Blueprint $table): void {
            $table->char('approval_case_digest', 64)->nullable();
        });
        Schema::table('agent_lesson_occurrences', function (Blueprint $table): void {
            $table->json('evidence')->nullable();
            $table->string('signal', 32)->nullable();
            $table->boolean('is_approval_evidence')->default(false);
        });
        Schema::table('review_decision_entries', function (Blueprint $table): void {
            $table->char('lesson_review_version', 64)->nullable();
        });
        Schema::table('agent_lesson_submissions', function (Blueprint $table): void {
            $table->string('case_result', 24)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('review_decision_entries', function (Blueprint $table): void {
            $table->dropColumn('lesson_review_version');
        });
        Schema::table('agent_lesson_submissions', function (Blueprint $table): void {
            $table->dropColumn('case_result');
        });
        Schema::table('agent_lessons', function (Blueprint $table): void {
            $table->dropColumn('approval_case_digest');
        });
        Schema::table('agent_lesson_occurrences', function (Blueprint $table): void {
            $table->dropColumn(['evidence', 'signal', 'is_approval_evidence']);
        });
        Schema::table('proposals', function (Blueprint $table): void {
            $table->dropIndex('proposals_canonical_drafts');
            $table->dropIndex(['canonical_proposal_id']);
            $table->dropColumn(['canonical_proposal_id', 'lesson_case_result']);
        });
    }
};
