<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Durable intake of uploaded documents (ADR 0030). `ingest_metadata` carries the provenance envelope from
 * the upload to publication, which copies it to the revision. `connector_deliveries.proposal_id` lets a
 * retried file replay the proposal it opened. Both are nullable: existing rows keep their meaning.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table): void {
            $table->json('ingest_metadata')->nullable();
        });
        Schema::table('connector_deliveries', function (Blueprint $table): void {
            $table->foreignUuid('proposal_id')->nullable()->index()->constrained('proposals')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('connector_deliveries', function (Blueprint $table): void {
            // SQLite keeps the index unless it is dropped before the column.
            $table->dropForeign(['proposal_id']);
            $table->dropIndex(['proposal_id']);
            $table->dropColumn('proposal_id');
        });
        Schema::table('proposals', function (Blueprint $table): void {
            $table->dropColumn('ingest_metadata');
        });
    }
};
