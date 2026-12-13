<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trust increases and personal data changes an API key asked for over MCP. A request changes
 * nothing: a person with the dedicated permission confirms it in the source drawer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_policy_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->index()->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('source_id')->constrained('sources')->cascadeOnDelete();
            $table->string('kind', 32);
            $table->string('trust_level', 16)->nullable();
            $table->boolean('allows_personal_data')->nullable();
            $table->foreignUuid('requested_by_principal_id')->nullable()->index('source_policy_requester_index')
                ->constrained('principals', indexName: 'source_policy_requester_fk')->nullOnDelete();
            $table->string('default_visibility', 32)->nullable();
            $table->boolean('is_shared')->nullable();
            // The source configuration the request was made for; a changed source makes it stale.
            $table->string('configuration_fingerprint', 64);
            $table->foreignUuid('api_key_id')->nullable()->index()->constrained('api_keys')->nullOnDelete();
            $table->datetimes();

            $table->unique(['source_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('source_policy_requests');
    }
};
