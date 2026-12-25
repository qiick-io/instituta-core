<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An agent can mark a lesson that removes a check, so the person must answer for it on its own (#881). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('review_decision_entries', function (Blueprint $table): void {
            $table->boolean('is_marked_removing_check')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('review_decision_entries', function (Blueprint $table): void {
            $table->dropColumn('is_marked_removing_check');
        });
    }
};
