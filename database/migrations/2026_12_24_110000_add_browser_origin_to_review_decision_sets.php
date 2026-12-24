<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A set without a key is either prepared by a person in the browser or lost its key. Only the first can be confirmed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('review_decision_sets', function (Blueprint $table): void {
            $table->boolean('is_prepared_in_browser')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('review_decision_sets', function (Blueprint $table): void {
            $table->dropColumn('is_prepared_in_browser');
        });
    }
};
