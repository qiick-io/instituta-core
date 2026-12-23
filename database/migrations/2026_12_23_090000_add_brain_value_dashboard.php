<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What the Value page needs beyond the daily totals: which client labels may be shown, and recent decisions. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brain_client_type_groups', function (Blueprint $table): void {
            $table->foreignUuid('organisation_id')->constrained()->cascadeOnDelete();
            $table->string('client_type', 16);
            // Only the outcome of the three-person minimum. The number of people is never stored.
            $table->string('display', 8);
            $table->date('day');
            $table->primary(['organisation_id', 'client_type']);
        });

        // Holds every counter, so a sum over a period never reads the rows themselves.
        Schema::table('brain_item_days', function (Blueprint $table): void {
            $table->index(['organisation_id', 'day', 'item_id', 'context_hits', 'search_hits', 'read_hits', 'lesson_deliveries'], 'brain_item_days_totals_index');
        });
        Schema::table('proposals', function (Blueprint $table): void {
            $table->index(['scope_type', 'scope_id', 'decided_at'], 'proposals_decided_index');
        });
        Schema::table('gap_reports', function (Blueprint $table): void {
            $table->index(['scope_type', 'scope_id', 'decided_at'], 'gap_reports_decided_index');
        });
    }

    public function down(): void
    {
        Schema::table('gap_reports', function (Blueprint $table): void {
            $table->dropIndex('gap_reports_decided_index');
        });
        Schema::table('proposals', function (Blueprint $table): void {
            $table->dropIndex('proposals_decided_index');
        });
        Schema::table('brain_item_days', function (Blueprint $table): void {
            $table->dropIndex('brain_item_days_totals_index');
        });
        Schema::dropIfExists('brain_client_type_groups');
    }
};
