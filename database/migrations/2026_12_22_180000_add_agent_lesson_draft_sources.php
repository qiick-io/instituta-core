<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_lessons', function (Blueprint $table): void {
            $table->string('draft_signal', 32)->nullable();
            $table->char('content_signature', 64)->nullable();
            $table->boolean('was_grouped')->default(false);
            $table->index(['product_id', 'content_signature'], 'agent_lessons_content_signature');
        });

        Schema::create('agent_lesson_occurrences', function (Blueprint $table): void {
            $table->foreignUuid('lesson_id')->constrained('agent_lessons')->cascadeOnDelete();
            $table->foreignUuid('task_item_id')->index()->constrained('items')->cascadeOnDelete();
            // The task the text came from. Only its readers may see that text.
            $table->boolean('is_origin')->default(false);
            $table->primary(['lesson_id', 'task_item_id']);
        });

        // One row per automatic draft, which outlives a rejected lesson so the daily limit still counts
        // it, and one per retry key of a report that was counted on an existing draft.
        Schema::create('agent_lesson_submissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('proposal_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignUuid('api_key_id')->nullable()->constrained('api_keys')->nullOnDelete();
            $table->uuid('idempotency_key')->nullable();
            $table->char('idempotency_fingerprint', 64)->nullable();
            $table->dateTime('created_at');
            $table->unique(['api_key_id', 'idempotency_key'], 'agent_lesson_submissions_retry_unique');
        });

        // No lesson, proposal, reviewer or time of day: the measure must not describe a person.
        Schema::create('agent_lesson_review_times', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('product_id')->index()->constrained()->cascadeOnDelete();
            $table->string('draft_signal', 32)->nullable();
            $table->boolean('is_grouped');
            $table->boolean('is_approved');
            $table->unsignedInteger('seconds')->nullable();
            $table->date('reviewed_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_lesson_review_times');
        Schema::dropIfExists('agent_lesson_submissions');
        Schema::dropIfExists('agent_lesson_occurrences');
        Schema::table('agent_lessons', function (Blueprint $table): void {
            $table->dropIndex('agent_lessons_content_signature');
            $table->dropColumn(['draft_signal', 'content_signature', 'was_grouped']);
        });
    }
};
