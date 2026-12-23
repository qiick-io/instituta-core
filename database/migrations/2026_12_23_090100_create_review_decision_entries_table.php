<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One chosen decision, pinned to the exact content the server described when it was prepared (#784). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_decision_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->index()->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('review_decision_set_id')->constrained('review_decision_sets')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            // A note belongs to what it is about and never outlives it.
            $table->foreignUuid('proposal_id')->nullable()->index()->constrained('proposals')->cascadeOnDelete();
            $table->foreignUuid('gap_report_id')->nullable()->index()->constrained('gap_reports')->cascadeOnDelete();
            $table->string('decision', 16);
            $table->string('note', 500)->nullable();
            $table->string('digest', 64);
            $table->string('result', 16)->nullable();
            $table->string('reason', 64)->nullable();
            $table->datetimes();
            $table->unique(['review_decision_set_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_decision_entries');
    }
};
