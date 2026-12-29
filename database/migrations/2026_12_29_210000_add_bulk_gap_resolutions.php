<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Expands the review counters and adds the details an owner can confirm for a gap. */
return new class extends Migration
{
    public function up(): void
    {
        // expand-safe: widen counters in place. Earlier versions can still read every existing row.
        Schema::table('review_decision_sets', function (Blueprint $table): void {
            $table->unsignedBigInteger('entries_count')->change();
        });
        Schema::table('review_decision_entries', function (Blueprint $table): void {
            $table->unsignedBigInteger('position')->change();
        });
        if (! Schema::hasColumn('gap_reports', 'resolution')) {
            Schema::table('gap_reports', function (Blueprint $table): void {
                $table->text('resolution')->nullable();
            });
        }
        if (! Schema::hasColumn('gap_reports', 'resolution_source_id')) {
            Schema::table('gap_reports', function (Blueprint $table): void {
                $table->uuid('resolution_source_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        // There is no lossless downgrade of confirmed resolutions or large decision sets.
    }
};
