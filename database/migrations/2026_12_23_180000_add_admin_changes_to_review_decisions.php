<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Admin changes that an agent prepared, next to the review decisions a person confirms (#812). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('review_decision_sets', function (Blueprint $table): void {
            $table->string('purpose', 16)->default('review');
        });

        Schema::table('review_decision_entries', function (Blueprint $table): void {
            $table->string('kind', 32)->nullable();
            // Encrypted, because an invitation names a person. Cleared when the set no longer waits.
            $table->text('payload')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('review_decision_entries', function (Blueprint $table): void {
            $table->dropColumn(['kind', 'payload']);
        });

        Schema::table('review_decision_sets', function (Blueprint $table): void {
            $table->dropColumn('purpose');
        });
    }
};
