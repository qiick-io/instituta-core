<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Options a decision rejected, rebuilt from its frontmatter at sync and native publication like the search index.
 * The item and its revisions stay the source of truth, so the table only adds and can be rebuilt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rejected_options', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->cascadeOnDelete();
            $table->foreignUuid('source_id')->index()->constrained('sources')->cascadeOnDelete();
            $table->foreignUuid('item_id')->constrained('items')->cascadeOnDelete();
            $table->string('option_key', 64);
            $table->string('option', 1024);
            $table->text('reason');
            $table->string('reconsider_when', 1024)->nullable();
            $table->json('aliases')->nullable();
            $table->string('reopened_by')->nullable();
            $table->datetimes();

            $table->unique(['item_id', 'option_key']);
            $table->index(['organisation_id', 'company_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rejected_options');
    }
};
