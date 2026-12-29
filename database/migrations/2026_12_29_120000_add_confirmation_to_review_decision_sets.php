<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Keeps the verified selection durable until the review worker finishes. */
return new class extends Migration
{
    private const string RECOVERY_INDEX = 'review_decision_sets_state_updated_at_index';

    /** MySQL can commit the column before the index or migration record is written. */
    public function up(): void
    {
        if (! Schema::hasColumn('review_decision_sets', 'confirmation')) {
            Schema::table('review_decision_sets', function (Blueprint $table): void {
                $table->longText('confirmation')->nullable();
            });
        }

        if (! Schema::hasIndex('review_decision_sets', self::RECOVERY_INDEX)) {
            Schema::table('review_decision_sets', function (Blueprint $table): void {
                $table->index(['state', 'updated_at'], self::RECOVERY_INDEX);
            });
        }
    }

    public function down(): void
    {
        Schema::table('review_decision_sets', function (Blueprint $table): void {
            $table->dropIndex(self::RECOVERY_INDEX);
            $table->dropColumn('confirmation');
        });
    }
};
