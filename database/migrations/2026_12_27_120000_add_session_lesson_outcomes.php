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
            $table->uuid('occurrence_key')->nullable(false)->change();
        });
        $this->replacePrimaryKey(['lesson_id', 'task_item_id', 'outcome'], ['lesson_id', 'occurrence_key', 'outcome']);
        Schema::table('agent_lesson_outcomes', function (Blueprint $table): void {
            $table->uuid('task_item_id')->nullable()->change();
        });
    }

    /**
     * MySQL with sql_require_primary_key refuses a table without a primary key even between two
     * statements, so it swaps the key in one. SQLite rebuilds the table for each change anyway.
     *
     * @param  list<string>  $from
     * @param  list<string>  $to
     */
    private function replacePrimaryKey(array $from, array $to): void
    {
        if (DB::getDriverName() === 'mysql' || DB::getDriverName() === 'mariadb') {
            DB::statement('alter table '.DB::getTablePrefix().'agent_lesson_outcomes drop primary key, add primary key ('.implode(', ', $to).')');

            return;
        }
        Schema::table('agent_lesson_outcomes', function (Blueprint $table) use ($from): void {
            $table->dropPrimary($from);
        });
        Schema::table('agent_lesson_outcomes', function (Blueprint $table) use ($to): void {
            $table->primary($to);
        });
    }

    public function down(): void
    {
        DB::table('agent_lesson_outcomes')->whereNull('task_item_id')->delete();
        Schema::table('agent_lesson_outcomes', function (Blueprint $table): void {
            $table->uuid('task_item_id')->nullable(false)->change();
        });
        $this->replacePrimaryKey(['lesson_id', 'occurrence_key', 'outcome'], ['lesson_id', 'task_item_id', 'outcome']);
        Schema::table('agent_lesson_outcomes', function (Blueprint $table): void {
            $table->dropColumn('occurrence_key');
        });
    }
};
