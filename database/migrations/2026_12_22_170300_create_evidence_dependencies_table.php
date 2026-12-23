<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which items a gap draft, and later the item it published, takes its text from (#753). The item
 * columns carry no foreign key on purpose: a deleted source must keep limiting the text derived
 * from it, and an item restored under its old identity must keep its limits.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('evidence_dependencies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('proposal_id')->nullable()->constrained('proposals')->nullOnDelete();
            $table->uuid('cited_item_id');
            $table->uuid('derived_item_id')->nullable();
            // False for a source of a cited item: it limits who reads the text, and its removal does not withdraw a draft.
            $table->boolean('is_direct')->default(true);
            $table->datetimes();
            $table->unique(['proposal_id', 'cited_item_id']);
            $table->index(['organisation_id', 'id'], 'evidence_dependencies_newest');
            $table->index(['derived_item_id', 'id'], 'evidence_dependencies_derived');
            // Finds the text that must inherit a source its own source gained.
            $table->index('cited_item_id', 'evidence_dependencies_cited');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('evidence_dependencies');
    }
};
