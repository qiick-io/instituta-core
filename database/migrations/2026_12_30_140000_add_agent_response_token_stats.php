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
        // A retry or a code rollback can leave some of the columns in place.
        $columns = array_flip(Schema::getColumnListing('contract_calls'));
        Schema::table('contract_calls', function (Blueprint $table) use ($columns): void {
            foreach (['response_token_estimate', 'response_omitted_count', 'response_repeated_items'] as $column) {
                if (! isset($columns[$column])) {
                    $table->unsignedInteger($column)->nullable();
                }
            }
            if (! isset($columns['response_has_session'])) {
                $table->boolean('response_has_session')->nullable();
            }
            foreach (['response_release' => 80, 'response_visibility' => 16] as $column => $length) {
                if (! isset($columns[$column])) {
                    $table->string($column, $length)->nullable();
                }
            }
        });

        Schema::whenTableDoesntHaveIndex('contract_calls', 'contract_calls_response_pending', function (Blueprint $table): void {
            $table->index(['organisation_id', 'response_repeated_items', 'response_token_estimate'], 'contract_calls_response_pending');
        });

        if (! Schema::hasTable('brain_response_days')) {
            Schema::create('brain_response_days', function (Blueprint $table): void {
                $table->date('day');
                $table->char('bucket', 32);
                $table->foreignUuid('organisation_id')->constrained()->cascadeOnDelete();
                $table->foreignUuid('company_id')->nullable()->constrained()->cascadeOnDelete();
                $table->foreignUuid('product_id')->nullable()->constrained()->cascadeOnDelete();
                $table->string('tool', 48);
                $table->string('top_visibility', 16);
                $table->string('release_label', 80)->nullable();
                // Release markers have no bin. Histogram rows carry frequencies that compose across scopes.
                $table->unsignedInteger('token_bin_upper')->nullable();
                $table->unsignedInteger('calls');
                $table->unsignedBigInteger('session_delivered_items');
                $table->unsignedBigInteger('repeated_items');
                $table->unsignedBigInteger('omitted_items');
                $table->unsignedBigInteger('omission_candidates');
                $table->primary(['day', 'bucket']);
            });
        }

        foreach (['organisation_id', 'company_id', 'product_id'] as $scopeColumn) {
            $columns = [$scopeColumn, 'day'];
            Schema::whenTableDoesntHaveIndex('brain_response_days', $columns, fn (Blueprint $table) => $table->index($columns));
        }

        // Keep the marker query off the histogram rows, which have no release label.
        Schema::whenTableDoesntHaveIndex('brain_response_days', 'brain_response_days_release_lookup', function (Blueprint $table): void {
            $table->index(['organisation_id', 'release_label', 'day'], 'brain_response_days_release_lookup');
        });
    }

    public function down(): void
    {
        // A full schema rollback removes the table before its parent tables. Retained
        // call measurements can rebuild the daily totals when the migration runs again.
        Schema::dropIfExists('brain_response_days');
        Schema::whenTableHasIndex('contract_calls', 'contract_calls_response_pending', function (Blueprint $table): void {
            $table->dropIndex('contract_calls_response_pending');
        });
        Schema::whenTableHasColumn('contract_calls', 'response_repeated_items', function (Blueprint $table): void {
            $table->dropColumn('response_repeated_items');
        });
    }
};
