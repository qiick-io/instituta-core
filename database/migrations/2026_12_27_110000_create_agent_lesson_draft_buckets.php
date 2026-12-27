<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL commits each CREATE, index and foreign key on its own. up() runs only while this migration is
        // unrecorded, so a table found here is what an interrupted run left behind: rebuild it. A lost bucket
        // only starts its key again with a full allowance.
        Schema::dropIfExists('agent_lesson_draft_buckets');
        Schema::create('agent_lesson_draft_buckets', function (Blueprint $table): void {
            $table->foreignUuid('organisation_id')->constrained()->cascadeOnDelete();
            // The UUID is the authenticated key, also for a connected app.
            $table->foreignUuid('api_key_id')->index()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('credits');
            $table->unsignedBigInteger('refilled_at_ms');
            $table->primary(['organisation_id', 'api_key_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_lesson_draft_buckets');
    }
};
