<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a lesson outcome stand on its context session when the task has no Instituta record. It only
 * relaxes a constraint, so the previous release keeps writing record outcomes as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The unique indexes first: both start with lesson_id, so its foreign key keeps an index on MySQL.
        Schema::table('agent_lesson_outcomes', function (Blueprint $table): void {
            // The session of an outcome without a record. No foreign key: the outcome outlives the session.
            $table->uuid('occurrence_session_id')->nullable();
            $table->unique(['lesson_id', 'task_item_id', 'outcome'], 'agent_lesson_outcomes_record_unique');
            $table->unique(['lesson_id', 'occurrence_session_id', 'outcome'], 'agent_lesson_outcomes_session_unique');
        });
        Schema::table('agent_lesson_outcomes', function (Blueprint $table): void {
            $table->dropPrimary(['lesson_id', 'task_item_id', 'outcome']);
        });
        Schema::table('agent_lesson_outcomes', function (Blueprint $table): void {
            $table->uuid('task_item_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('agent_lesson_outcomes', function (Blueprint $table): void {
            $table->dropUnique('agent_lesson_outcomes_session_unique');
            $table->dropUnique('agent_lesson_outcomes_record_unique');
            $table->dropColumn('occurrence_session_id');
        });
    }
};
