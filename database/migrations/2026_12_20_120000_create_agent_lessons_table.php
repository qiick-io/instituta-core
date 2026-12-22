<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_lessons', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('product_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignUuid('source_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignUuid('proposal_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignUuid('item_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->foreignUuid('native_revision_id')->nullable()->index()->constrained('item_revisions')->nullOnDelete();
            $table->string('activity_type', 32);
            $table->string('outcome_kind', 16);
            $table->string('situation', 280);
            $table->string('what_happened', 280);
            $table->string('takeaway', 280);
            $table->json('scope');
            $table->dateTime('expires_at');
            $table->index(['organisation_id', 'product_id', 'activity_type', 'expires_at'], 'agent_lessons_activity_expiry');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_lessons');
    }
};
