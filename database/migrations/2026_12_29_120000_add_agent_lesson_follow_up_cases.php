<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A restart after MySQL commits the ALTER can safely finish the migration record.
        if (Schema::hasColumn('agent_lesson_occurrences', 'is_follow_up')) {
            return;
        }

        Schema::table('agent_lesson_occurrences', function (Blueprint $table): void {
            $table->boolean('is_follow_up')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('agent_lesson_occurrences', function (Blueprint $table): void {
            $table->dropColumn('is_follow_up');
        });
    }
};
