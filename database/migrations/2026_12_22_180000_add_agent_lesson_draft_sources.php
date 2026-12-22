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
            $table->index(['product_id', 'content_signature'], 'agent_lessons_content_signature');
        });

        Schema::create('agent_lesson_occurrences', function (Blueprint $table): void {
            $table->foreignUuid('lesson_id')->constrained('agent_lessons')->cascadeOnDelete();
            $table->char('occurrence_hash', 64);
            $table->primary(['lesson_id', 'occurrence_hash']);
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
        Schema::dropIfExists('agent_lesson_occurrences');
        Schema::table('agent_lessons', function (Blueprint $table): void {
            $table->dropIndex('agent_lessons_content_signature');
            $table->dropColumn(['draft_signal', 'content_signature']);
        });
    }
};
