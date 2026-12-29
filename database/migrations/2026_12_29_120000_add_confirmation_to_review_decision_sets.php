<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Keeps the verified selection durable until the review worker finishes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('review_decision_sets', function (Blueprint $table): void {
            $table->longText('confirmation')->nullable();
            $table->index(['state', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::table('review_decision_sets', function (Blueprint $table): void {
            $table->dropIndex(['state', 'updated_at']);
            $table->dropColumn('confirmation');
        });
    }
};
