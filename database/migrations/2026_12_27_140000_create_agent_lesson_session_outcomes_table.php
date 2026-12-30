<?php

declare(strict_types=1);

use App\Services\ResumableSchemaService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Outcomes reported on a context session without a task record, in their own tables. agent_lesson_outcomes is
 * not touched, so the previous release keeps writing it and no lock is taken on it. A retry after a partial failure
 * completes what is missing through ResumableSchemaService.
 */
return new class extends Migration
{
    /** Seconds to wait for a metadata lock before failing, instead of queueing writers behind the DDL. */
    private const int LOCK_WAIT_SECONDS = 5;

    public function up(): void
    {
        $isMysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        $previous = $isMysql ? (int) DB::selectOne('select @@session.lock_wait_timeout as seconds')->seconds : null;
        if ($isMysql) {
            DB::statement('set session lock_wait_timeout = '.self::LOCK_WAIT_SECONDS);
        }
        try {
            $this->createTables();
        } finally {
            if ($previous !== null) {
                DB::statement('set session lock_wait_timeout = '.$previous);
            }
        }
    }

    private function createTables(): void
    {
        if (! Schema::hasTable('agent_lesson_session_outcomes')) {
            Schema::create('agent_lesson_session_outcomes', function (Blueprint $table): void {
                $table->foreignUuid('lesson_id')->constrained('agent_lessons')->cascadeOnDelete();
                // Keyed hash of the lesson and the session: it tells sessions apart within one lesson only.
                $table->char('session_key', 64);
                $table->string('outcome', 16);
                $table->string('delivery', 24);
                $table->char('operator_key', 64)->nullable();
                $table->date('recorded_on');
                $table->date('counted_on')->nullable();
                // Cleared when the session expires, as on agent_lesson_outcomes.
                $table->foreignUuid('agent_session_id')->nullable()->index()->constrained()->nullOnDelete();
                $table->primary(['lesson_id', 'session_key', 'outcome']);
            });
        }
        // MySQL commits each step on its own, so a retry completes what an interrupted run left out.
        $schema = app(ResumableSchemaService::class);
        $table = 'agent_lesson_session_outcomes';
        $schema->column($table, 'lesson_id', static fn (Blueprint $blueprint) => $blueprint->uuid('lesson_id'));
        $schema->column($table, 'session_key', static fn (Blueprint $blueprint) => $blueprint->char('session_key', 64));
        $schema->column($table, 'outcome', static fn (Blueprint $blueprint) => $blueprint->string('outcome', 16));
        $schema->column($table, 'delivery', static fn (Blueprint $blueprint) => $blueprint->string('delivery', 24));
        $schema->column($table, 'operator_key', static fn (Blueprint $blueprint) => $blueprint->char('operator_key', 64)->nullable());
        $schema->column($table, 'recorded_on', static fn (Blueprint $blueprint) => $blueprint->date('recorded_on'));
        $schema->column($table, 'counted_on', static fn (Blueprint $blueprint) => $blueprint->date('counted_on')->nullable());
        $schema->column($table, 'agent_session_id', static fn (Blueprint $blueprint) => $blueprint->uuid('agent_session_id')->nullable());
        $schema->primary($table, ['lesson_id', 'session_key', 'outcome']);
        $schema->index($table, ['agent_session_id']);
        $schema->cascadingForeign($table, 'lesson_id', 'agent_lessons');
        $schema->nullingForeign($table, 'agent_session_id', 'agent_sessions');

        // The task record a session reported, so its session reports count once with it.
        if (! Schema::hasTable('agent_lesson_session_records')) {
            Schema::create('agent_lesson_session_records', function (Blueprint $table): void {
                $table->foreignUuid('lesson_id')->constrained('agent_lessons')->cascadeOnDelete();
                $table->char('session_key', 64);
                $table->foreignUuid('task_item_id')->index()->constrained('items')->cascadeOnDelete();
                $table->primary(['lesson_id', 'session_key']);
            });
        }
        $table = 'agent_lesson_session_records';
        $schema->column($table, 'lesson_id', static fn (Blueprint $blueprint) => $blueprint->uuid('lesson_id'));
        $schema->column($table, 'session_key', static fn (Blueprint $blueprint) => $blueprint->char('session_key', 64));
        $schema->column($table, 'task_item_id', static fn (Blueprint $blueprint) => $blueprint->uuid('task_item_id'));
        $schema->primary($table, ['lesson_id', 'session_key']);
        $schema->index($table, ['task_item_id']);
        $schema->cascadingForeign($table, 'lesson_id', 'agent_lessons');
        $schema->cascadingForeign($table, 'task_item_id', 'items');
    }

    /** Forward-only once it holds reports: rolling back must not delete what agents reported. */
    public function down(): void
    {
        if (Schema::hasTable('agent_lesson_session_outcomes') && DB::table('agent_lesson_session_outcomes')->exists()) {
            throw new RuntimeException('agent_lesson_session_outcomes holds lesson outcomes. Roll the code back without this migration.');
        }
        Schema::dropIfExists('agent_lesson_session_records');
        Schema::dropIfExists('agent_lesson_session_outcomes');
    }
};
