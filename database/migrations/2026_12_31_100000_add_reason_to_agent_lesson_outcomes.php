<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Optional short reason on a lesson outcome report, screened like other agent prose. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('agent_lesson_outcomes', 'reason')) {
            Schema::table('agent_lesson_outcomes', function (Blueprint $table): void {
                $table->string('reason', 200)->nullable();
            });
        }

        if (! Schema::hasColumn('agent_lesson_session_outcomes', 'reason')) {
            Schema::table('agent_lesson_session_outcomes', function (Blueprint $table): void {
                $table->string('reason', 200)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('agent_lesson_session_outcomes', function (Blueprint $table): void {
            $table->dropColumn('reason');
        });

        Schema::table('agent_lesson_outcomes', function (Blueprint $table): void {
            $table->dropColumn('reason');
        });
    }
};
