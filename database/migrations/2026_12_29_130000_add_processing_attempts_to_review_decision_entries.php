<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Counts attempts even when a worker dies before it can record an entry's result. */
return new class extends Migration
{
    /** MySQL commits each column separately, so a retry may find only the counter. */
    public function up(): void
    {
        if (! Schema::hasColumn('review_decision_entries', 'processing_attempts')) {
            Schema::table('review_decision_entries', function (Blueprint $table): void {
                $table->unsignedSmallInteger('processing_attempts')->default(0);
            });
        }

        if (! Schema::hasColumn('review_decision_entries', 'processing_started_at')) {
            Schema::table('review_decision_entries', function (Blueprint $table): void {
                $table->dateTime('processing_started_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('review_decision_entries', function (Blueprint $table): void {
            $table->dropColumn(['processing_attempts', 'processing_started_at']);
        });
    }
};
