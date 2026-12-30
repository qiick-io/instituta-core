<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Persists progress and per-gap refusals while a review set is prepared in the queue. */
return new class extends Migration
{
    public function up(): void
    {
        // A server can commit the first ALTER before the second runs.
        if (! Schema::hasColumn('review_decision_sets', 'preparation_position')) {
            Schema::table('review_decision_sets', function (Blueprint $table): void {
                $table->unsignedSmallInteger('preparation_position')->nullable();
            });
        }

        if (! Schema::hasColumn('review_decision_sets', 'preparation_refusals')) {
            Schema::table('review_decision_sets', function (Blueprint $table): void {
                $table->json('preparation_refusals')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('review_decision_sets', function (Blueprint $table): void {
            $table->dropColumn(['preparation_position', 'preparation_refusals']);
        });
    }
};
