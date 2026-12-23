<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Links repeated mistakes to a lesson and records how a lesson ended, in place on installed databases. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_lesson_occurrences', function (Blueprint $table): void {
            // Keyed hash of this lesson and the key's issuer: it separates operators within one
            // lesson, and cannot be joined across lessons to count one person's mistakes.
            $table->char('operator_key', 64)->nullable();
            $table->date('recorded_on')->nullable();
            // The day its task was counted for the lesson's activity. Only such cases enter a rate.
            $table->date('counted_on')->nullable();
            $table->foreignUuid('agent_session_id')->nullable()->index()->constrained()->nullOnDelete();
        });

        Schema::create('agent_lesson_outcomes', function (Blueprint $table): void {
            $table->foreignUuid('lesson_id')->constrained('agent_lessons')->cascadeOnDelete();
            $table->foreignUuid('task_item_id')->index()->constrained('items')->cascadeOnDelete();
            $table->string('outcome', 16);
            $table->string('delivery', 24);
            $table->char('operator_key', 64)->nullable();
            $table->date('recorded_on');
            $table->date('counted_on')->nullable();
            $table->foreignUuid('agent_session_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->primary(['lesson_id', 'task_item_id', 'outcome']);
        });

        Schema::create('agent_lesson_endings', function (Blueprint $table): void {
            $table->foreignUuid('lesson_id')->primary()->constrained('agent_lessons')->cascadeOnDelete();
            $table->string('ending', 24);
            // The rule that replaces the lesson, or the entry that was corrected. No foreign key on
            // purpose: a deleted entry must keep limiting who reads the note about it.
            $table->uuid('reference_item_id')->nullable();
            $table->json('case_item_ids')->nullable();
            $table->json('improvement')->nullable();
            $table->boolean('is_sole_reviewer');
            $table->text('note')->nullable();
            $table->foreignUuid('ended_by_principal_id')->nullable()->index()->constrained('principals')->nullOnDelete();
            $table->dateTime('ended_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_lesson_endings');
        Schema::dropIfExists('agent_lesson_outcomes');
        Schema::table('agent_lesson_occurrences', function (Blueprint $table): void {
            $table->dropForeign(['agent_session_id']);
            $table->dropIndex(['agent_session_id']);
            $table->dropColumn(['operator_key', 'recorded_on', 'counted_on', 'agent_session_id']);
        });
    }
};
