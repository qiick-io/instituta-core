<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a lesson outcome stand on its context session when the task has no Instituta record. The task
 * record or, without one, the session becomes the occurrence key of the primary key. No row changes meaning.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_lesson_outcomes', function (Blueprint $table): void {
            // The task record, or the session of an outcome without one. No foreign key: the outcome outlives the session.
            $table->uuid('occurrence_key')->nullable();
            // Keeps an index for the lesson_id foreign key on MySQL while the primary key is replaced.
            $table->index('lesson_id');
        });
        DB::table('agent_lesson_outcomes')->update(['occurrence_key' => DB::raw('task_item_id')]);
        Schema::table('agent_lesson_outcomes', function (Blueprint $table): void {
            $table->dropPrimary(['lesson_id', 'task_item_id', 'outcome']);
        });
        Schema::table('agent_lesson_outcomes', function (Blueprint $table): void {
            $table->uuid('task_item_id')->nullable()->change();
            $table->uuid('occurrence_key')->nullable(false)->change();
            $table->primary(['lesson_id', 'occurrence_key', 'outcome']);
        });
    }

    public function down(): void
    {
        DB::table('agent_lesson_outcomes')->whereNull('task_item_id')->delete();
        Schema::table('agent_lesson_outcomes', function (Blueprint $table): void {
            $table->dropPrimary(['lesson_id', 'occurrence_key', 'outcome']);
        });
        Schema::table('agent_lesson_outcomes', function (Blueprint $table): void {
            $table->uuid('task_item_id')->nullable(false)->change();
            $table->primary(['lesson_id', 'task_item_id', 'outcome']);
            $table->dropColumn('occurrence_key');
        });
    }
};
