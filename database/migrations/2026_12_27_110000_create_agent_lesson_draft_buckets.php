<?php

declare(strict_types=1);

use App\Services\ResumableSchemaService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A table left by an interrupted run keeps its buckets and gets only what it is missing. */
    public function up(): void
    {
        if (! Schema::hasTable('agent_lesson_draft_buckets')) {
            Schema::create('agent_lesson_draft_buckets', function (Blueprint $table): void {
                $table->foreignUuid('organisation_id')->constrained()->cascadeOnDelete();
                // The UUID is the authenticated key, also for a connected app.
                $table->foreignUuid('api_key_id')->index()->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('credits');
                $table->unsignedBigInteger('refilled_at_ms');
                $table->primary(['organisation_id', 'api_key_id']);
            });
        }
        $schema = app(ResumableSchemaService::class);
        $table = 'agent_lesson_draft_buckets';
        $schema->column($table, 'organisation_id', static fn (Blueprint $blueprint) => $blueprint->uuid('organisation_id'));
        $schema->column($table, 'api_key_id', static fn (Blueprint $blueprint) => $blueprint->uuid('api_key_id'));
        $schema->column($table, 'credits', static fn (Blueprint $blueprint) => $blueprint->unsignedBigInteger('credits'));
        $schema->column($table, 'refilled_at_ms', static fn (Blueprint $blueprint) => $blueprint->unsignedBigInteger('refilled_at_ms'));
        $schema->primary($table, ['organisation_id', 'api_key_id']);
        $schema->index($table, ['api_key_id']);
        $schema->cascadingForeign($table, 'organisation_id', 'organisations');
        $schema->cascadingForeign($table, 'api_key_id', 'api_keys');
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_lesson_draft_buckets');
    }
};
