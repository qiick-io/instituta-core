<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Starts the usage history: a few more facts on each brain call, and daily totals without people. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contract_calls', function (Blueprint $table): void {
            // No foreign key: it would rebuild the table on MySQL and lock the product on every call.
            $table->uuid('target_product_id')->nullable();
            $table->string('client_type', 16)->nullable();
            $table->string('activity_type', 32)->nullable();
            $table->string('result_kind', 16)->nullable();
            $table->boolean('is_low_relevance')->nullable();
            $table->string('top_visibility', 16)->nullable();
            $table->json('sections')->nullable();
            $table->boolean('is_task_start')->default(false);
        });

        Schema::table('agent_lesson_deliveries', function (Blueprint $table): void {
            $table->index('delivered_at');
        });

        // One row per day processed. A closed day is final.
        Schema::create('brain_usage_days', function (Blueprint $table): void {
            $table->date('day')->primary();
            $table->dateTime('rolled_up_at');
            $table->dateTime('closed_at')->nullable();
        });

        Schema::create('brain_call_days', function (Blueprint $table): void {
            $table->date('day');
            // Hash of the dimensions below. Several are nullable, and NULLs are distinct in unique indexes.
            $table->char('bucket', 32);
            $table->foreignUuid('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('company_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('product_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('operation', 16);
            $table->string('client_type', 16)->nullable();
            $table->string('activity_type', 32)->nullable();
            $table->string('top_visibility', 16)->nullable();
            $table->unsignedInteger('calls');
            $table->unsignedInteger('tasks');
            $table->unsignedInteger('governing_calls');
            $table->unsignedInteger('evidence_calls');
            $table->unsignedInteger('empty_calls');
            $table->unsignedInteger('relevance_measured_calls');
            $table->unsignedInteger('low_relevance_calls');
            $table->primary(['day', 'bucket']);
            $table->index(['organisation_id', 'day']);
            $table->index(['company_id', 'day']);
            $table->index(['product_id', 'day']);
        });

        Schema::create('brain_item_days', function (Blueprint $table): void {
            $table->foreignUuid('item_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $anchor = $table->string('anchor');
            $connection = Schema::getConnection();
            if ($connection instanceof MySqlConnection) {
                // Anchors renamed within a day can differ only by case or accent.
                $anchor->collation($connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin');
            }
            $table->foreignUuid('organisation_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('context_hits');
            $table->unsignedInteger('search_hits');
            $table->unsignedInteger('read_hits');
            $table->unsignedInteger('lesson_deliveries');
            $table->primary(['item_id', 'day', 'anchor']);
            $table->index(['organisation_id', 'day']);
            $table->index('day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('brain_item_days');
        Schema::dropIfExists('brain_call_days');
        Schema::dropIfExists('brain_usage_days');
        Schema::table('agent_lesson_deliveries', function (Blueprint $table): void {
            $table->dropIndex(['delivered_at']);
        });
        Schema::table('contract_calls', function (Blueprint $table): void {
            $table->dropColumn([
                'target_product_id', 'client_type', 'activity_type', 'result_kind',
                'is_low_relevance', 'top_visibility', 'sections', 'is_task_start',
            ]);
        });
    }
};
