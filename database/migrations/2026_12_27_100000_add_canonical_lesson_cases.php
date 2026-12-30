<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Each column and index is guarded: MySQL commits DDL statement by statement, so an interrupted run can be repeated. */
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table): void {
            if (! Schema::hasColumn('proposals', 'canonical_proposal_id')) {
                // Keep the alias closed even if erasure removes its canonical proposal.
                $table->uuid('canonical_proposal_id')->nullable();
            }
            if (! Schema::hasColumn('proposals', 'lesson_case_result')) {
                $table->string('lesson_case_result', 24)->nullable();
            }
        });
        Schema::table('proposals', function (Blueprint $table): void {
            if (! Schema::hasIndex('proposals', ['canonical_proposal_id'])) {
                $table->index(['canonical_proposal_id']);
            }
            if (! Schema::hasIndex('proposals', 'proposals_canonical_drafts')) {
                $table->index(['organisation_id', 'source_id', 'status', 'canonical_proposal_id'], 'proposals_canonical_drafts');
            }
        });
        $this->addMissing('agent_lessons', 'approval_case_digest', static fn (Blueprint $table) => $table->char('approval_case_digest', 64)->nullable());
        $this->addMissing('agent_lesson_occurrences', 'evidence', static fn (Blueprint $table) => $table->json('evidence')->nullable());
        $this->addMissing('agent_lesson_occurrences', 'signal', static fn (Blueprint $table) => $table->string('signal', 32)->nullable());
        $this->addMissing('agent_lesson_occurrences', 'is_approval_evidence', static fn (Blueprint $table) => $table->boolean('is_approval_evidence')->default(false));
        $this->addMissing('review_decision_entries', 'lesson_review_version', static fn (Blueprint $table) => $table->char('lesson_review_version', 64)->nullable());
        $this->addMissing('agent_lesson_submissions', 'case_result', static fn (Blueprint $table) => $table->string('case_result', 24)->nullable());
    }

    /** @param  Closure(Blueprint): mixed  $add */
    private function addMissing(string $table, string $column, Closure $add): void
    {
        if (! Schema::hasColumn($table, $column)) {
            Schema::table($table, static fn (Blueprint $blueprint) => $add($blueprint));
        }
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
