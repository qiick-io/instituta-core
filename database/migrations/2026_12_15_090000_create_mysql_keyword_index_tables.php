<?php

declare(strict_types=1);

use App\Services\MysqlKeywordIndexService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Build the full-text index on an empty projection so the live sections table stays writable. */
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        Schema::create('mysql_keyword_sections', function (Blueprint $table): void {
            $table->engine('InnoDB');
            $table->foreignUuid('section_id')->primary()->constrained('item_sections')->cascadeOnDelete();
            $table->foreignUuid('item_id')->index()->constrained('items')->cascadeOnDelete();
            $table->unsignedInteger('tokens');
            $table->longText('words');
            $table->fullText('words');
        });

        Schema::create('mysql_keyword_item_frequencies', function (Blueprint $table): void {
            $table->foreignUuid('item_id')->primary()->constrained('items')->cascadeOnDelete();
            $table->unsignedInteger('documents');
            $table->json('frequencies');
        });

        Schema::create('mysql_keyword_index_status', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('ready')->default(false);
            $table->unsignedInteger('schema_version')->default(1);
            $table->uuid('last_item_id')->nullable();
        });

        DB::table('mysql_keyword_index_status')->insert(['id' => 1, 'ready' => ! DB::table('item_sections')->exists()]);
        app()->forgetInstance(MysqlKeywordIndexService::class);
    }

    /** Only the regenerable search projections belong to this migration. */
    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            Schema::dropIfExists('mysql_keyword_index_status');
            app()->forgetInstance(MysqlKeywordIndexService::class);
            Schema::dropIfExists('mysql_keyword_item_frequencies');
            Schema::dropIfExists('mysql_keyword_sections');
        }
    }
};
