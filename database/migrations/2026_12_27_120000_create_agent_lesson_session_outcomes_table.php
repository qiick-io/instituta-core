<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Outcomes reported on a context session without a task record, in their own tables. agent_lesson_outcomes is
 * not touched, so the previous release keeps writing it and no lock is taken on it. Each step is idempotent,
 * so a retry after a partial failure continues where it stopped.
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

        // The task record a session reported, so its session reports count once with it.
        if (! Schema::hasTable('agent_lesson_session_records')) {
            Schema::create('agent_lesson_session_records', function (Blueprint $table): void {
                $table->foreignUuid('lesson_id')->constrained('agent_lessons')->cascadeOnDelete();
                $table->char('session_key', 64);
                $table->foreignUuid('task_item_id')->index()->constrained('items')->cascadeOnDelete();
                $table->primary(['lesson_id', 'session_key']);
            });
        }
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
