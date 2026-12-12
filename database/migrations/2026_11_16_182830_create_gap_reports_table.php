<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gaps and contradictions agents report in the brain (#229). A report changes nothing in the
 * brain; owners turn it into a proposal or dismiss it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gap_reports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->index()->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->cascadeOnDelete();
            $table->string('scope_type', 16);
            $table->uuid('scope_id');
            $table->string('kind', 16);
            $table->string('status', 16)->default('open')->index();
            $table->string('summary', 2000);
            $table->text('question')->nullable();
            $table->json('related')->nullable();
            $table->foreignUuid('reported_by_principal_id')->index()->constrained('principals')->cascadeOnDelete();
            $table->foreignUuid('api_key_id')->nullable()->index()->constrained('api_keys')->nullOnDelete();
            // The Idempotency-Key the API key sent (#379): a retry finds this row instead of creating another.
            $table->uuid('idempotency_key')->nullable();
            $table->string('idempotency_fingerprint', 64)->nullable();
            $table->foreignId('decided_by_user_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->dateTime('decided_at')->nullable();
            $table->foreignUuid('proposal_id')->nullable()->index()->constrained('proposals')->nullOnDelete();
            $table->datetimes();

            $table->index(['scope_type', 'scope_id']);
            $table->unique(['api_key_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gap_reports');
    }
};
