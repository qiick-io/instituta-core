<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Display names of areas, and the retry binding of admin changes over MCP (#796). */
return new class extends Migration
{
    public function up(): void
    {
        // Items keep the area as text. A row only names it, or lets it exist before it has content.
        Schema::create('brain_areas', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->string('key');
            $table->string('name', 100);
            $table->datetimes();
            $table->unique(['organisation_id', 'key']);
        });

        Schema::create('mcp_admin_changes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->index()->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('api_key_id')->constrained('api_keys')->cascadeOnDelete();
            $table->uuid('idempotency_key')->nullable();
            $table->string('idempotency_fingerprint', 64)->nullable();
            // The created client, product or area. No foreign key: the kinds live in different tables.
            $table->uuid('record_id')->nullable();
            $table->datetimes();
            $table->unique(['api_key_id', 'idempotency_key']);
            $table->index(['api_key_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_admin_changes');
        Schema::dropIfExists('brain_areas');
    }
};
