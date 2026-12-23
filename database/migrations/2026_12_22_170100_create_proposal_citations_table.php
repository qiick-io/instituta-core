<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The sections a gap draft quotes, pinned to the revision the server checked (#753). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposal_citations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->index()->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('proposal_id')->index()->constrained('proposals')->cascadeOnDelete();
            // A quote is a copy of the item's text, so it never outlives the item.
            $table->foreignUuid('item_id')->index()->constrained('items')->cascadeOnDelete();
            $table->foreignUuid('item_revision_id')->nullable()->index()->constrained('item_revisions')->nullOnDelete();
            $table->string('anchor');
            $table->string('section_hash', 64);
            $table->string('quote', 300)->nullable();
            $table->datetimes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_citations');
    }
};
