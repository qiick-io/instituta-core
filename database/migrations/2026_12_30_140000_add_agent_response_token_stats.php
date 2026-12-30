<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Keeps new response measurements separate from the older estimate of selected context. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contract_calls', function (Blueprint $table): void {
            $table->unsignedInteger('response_token_estimate')->nullable();
            $table->unsignedInteger('response_omitted_count')->nullable();
            $table->unsignedInteger('response_repeated_items')->nullable();
            $table->boolean('response_has_session')->nullable();
            $table->string('response_release', 80)->nullable();
            $table->string('response_visibility', 16)->nullable();
            $table->index(['organisation_id', 'response_repeated_items', 'response_token_estimate'], 'contract_calls_response_pending');
        });

        Schema::create('brain_response_days', function (Blueprint $table): void {
            $table->date('day');
            $table->char('bucket', 32);
            $table->foreignUuid('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('company_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('product_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('tool', 48);
            $table->boolean('has_session');
            $table->string('top_visibility', 16);
            $table->string('release_label', 80)->nullable();
            // Weight each estimate by its frequency so percentiles compose across scope and release.
            $table->unsignedInteger('token_estimate');
            $table->unsignedInteger('calls');
            $table->unsignedBigInteger('session_delivered_items');
            $table->unsignedBigInteger('repeated_items');
            $table->unsignedBigInteger('omitted_items');
            $table->unsignedBigInteger('omission_candidates');
            $table->primary(['day', 'bucket']);
            $table->index(['organisation_id', 'day']);
            $table->index(['company_id', 'day']);
            $table->index(['product_id', 'day']);
        });
    }

    public function down(): void
    {
        // Earlier releases ignore the added measurements. Retain the history on rollback.
    }
};
