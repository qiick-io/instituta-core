<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Counts attempts even when a worker dies before it can record an entry's result. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('review_decision_entries', function (Blueprint $table): void {
            $table->unsignedSmallInteger('processing_attempts')->default(0);
            $table->dateTime('processing_started_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('review_decision_entries', function (Blueprint $table): void {
            $table->dropColumn(['processing_attempts', 'processing_started_at']);
        });
    }
};
