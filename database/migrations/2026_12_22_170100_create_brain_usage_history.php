<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
            // Null until the daily totals include the call. The rollup sets both in one transaction.
            $table->dateTime('rolled_up_at')->nullable();
            $table->index(['organisation_id', 'rolled_up_at']);
            $table->index('target_product_id');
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
            // Keyed hash of the section anchor, or empty for the whole item.
            $table->string('section_key', 32);
            $table->foreignUuid('organisation_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('context_hits');
            $table->unsignedInteger('search_hits');
            $table->unsignedInteger('read_hits');
            $table->unsignedInteger('lesson_deliveries');
            $table->primary(['item_id', 'day', 'section_key']);
            $table->index(['organisation_id', 'day']);
            $table->index('day');
        });

        // Later deliveries are counted as they happen. These would otherwise expire with their sessions.
        DB::table('brain_item_days')->insertUsing(
            ['item_id', 'day', 'section_key', 'organisation_id', 'context_hits', 'search_hits', 'read_hits', 'lesson_deliveries'],
            DB::table('agent_lesson_deliveries')->join('agent_lessons', 'agent_lessons.id', '=', 'agent_lesson_deliveries.lesson_id')
                ->whereNotNull('agent_lessons.item_id')->groupByRaw('agent_lessons.item_id, date(delivered_at), agent_lessons.organisation_id')
                ->selectRaw("agent_lessons.item_id, date(delivered_at), '', agent_lessons.organisation_id, 0, 0, 0, count(*)"),
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('brain_item_days');
        Schema::dropIfExists('brain_call_days');
        Schema::table('contract_calls', function (Blueprint $table): void {
            $table->dropIndex(['organisation_id', 'rolled_up_at']);
            $table->dropIndex(['target_product_id']);
            $table->dropColumn([
                'target_product_id', 'client_type', 'activity_type', 'result_kind',
                'is_low_relevance', 'top_visibility', 'sections', 'is_task_start', 'rolled_up_at',
            ]);
        });
    }
};
