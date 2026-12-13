<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What each sync changed, per item (#228), so agents that keep a memory of the brain read only
 * what changed since they last looked. Removed items keep a row (a tombstone) after the item
 * itself is gone, so `item_id` has no foreign key. Company and product rows cascade, never null
 * out, so an erased client's history cannot surface at organisation level.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('item_changes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->cascadeOnDelete();
            $table->foreignUuid('source_id')->index()->constrained('sources')->cascadeOnDelete();
            $table->uuid('item_id');
            $table->string('kind', 16);
            $table->string('stable_key');
            $table->string('previous_path')->nullable();
            $table->foreignUuid('vault_version_id')->nullable()->index()->constrained('vault_versions')->cascadeOnDelete();
            $table->string('path');
            $table->string('title');
            $table->string('area');
            $table->string('visibility');
            $table->string('trust_level', 16)->default('untrusted');
            $table->string('status', 16);
            $table->string('superseded_by')->nullable();
            $table->string('commit')->nullable();
            $table->json('changed_sections')->nullable();
            $table->dateTime('changed_at')->index();
            $table->uuid('personal_data_consent_id')->nullable();
            $table->unsignedBigInteger('binding_generation')->default(0);
            $table->foreignUuid('from_revision_id')->nullable()->index()->constrained('item_revisions')->nullOnDelete();
            $table->foreignUuid('to_revision_id')->nullable()->index()->constrained('item_revisions')->nullOnDelete();

            $table->index(['organisation_id', 'company_id', 'product_id']);
            $table->index('item_id');
            $table->index(['organisation_id', 'item_id', 'changed_at']);
        });

        // MySQL's migrate:fresh leaves views unless --drop-views is passed.
        DB::statement('DROP VIEW IF EXISTS published_item_changes');
        DB::statement('CREATE VIEW published_item_changes AS
            SELECT item_changes.* FROM item_changes
            LEFT JOIN vault_versions ON vault_versions.id = item_changes.vault_version_id
            WHERE item_changes.vault_version_id IS NULL OR vault_versions.sequence IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS published_item_changes');
        Schema::dropIfExists('item_changes');
    }
};
