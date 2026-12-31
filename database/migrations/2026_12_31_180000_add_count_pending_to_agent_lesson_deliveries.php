<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks a lesson delivery whose daily total is still to be added, so the usage rollup can count it
 * when the write after the claim failed, and never counts one twice. Existing deliveries and those of
 * an older build were counted with their claim, so the default is false.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('agent_lesson_deliveries', 'is_count_pending')) {
            Schema::table('agent_lesson_deliveries', function (Blueprint $table): void {
                $table->boolean('is_count_pending')->default(false);
                $table->index('is_count_pending', 'agent_lesson_deliveries_count_pending');
            });
        }
    }

    public function down(): void
    {
        Schema::table('agent_lesson_deliveries', function (Blueprint $table): void {
            $table->dropIndex('agent_lesson_deliveries_count_pending');
            $table->dropColumn('is_count_pending');
        });
    }
};
