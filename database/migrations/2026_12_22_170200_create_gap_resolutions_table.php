<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Idempotency-Key of a gap resolution (#753). One call can cover several gaps and a later
 * result replaces their triage rows, so neither can hold the binding a retry looks up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gap_resolutions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->index()->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('api_key_id')->constrained('api_keys')->cascadeOnDelete();
            $table->uuid('idempotency_key');
            $table->string('idempotency_fingerprint', 64);
            $table->string('outcome', 16);
            $table->json('gap_report_ids');
            $table->foreignUuid('proposal_id')->nullable()->index()->constrained('proposals')->nullOnDelete();
            $table->datetimes();
            $table->unique(['api_key_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gap_resolutions');
    }
};
