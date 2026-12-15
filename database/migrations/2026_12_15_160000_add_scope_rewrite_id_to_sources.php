<?php

declare(strict_types=1);

use App\Services\Authorization\BrainPerimeterViewsService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $isSqlite = DB::getDriverName() === 'sqlite';
        Schema::table('sources', static function (Blueprint $table) use ($isSqlite): void {
            $table->uuid('scope_rewrite_id')->nullable();
            if (! $isSqlite) {
                $table->foreignUuid('scope_rewrite_company_id')->nullable()->constrained('companies')->restrictOnDelete();
                $table->foreignUuid('scope_rewrite_product_id')->nullable()->constrained('products')->restrictOnDelete();
            }

            $table->unsignedBigInteger('scope_rewrite_actor_id')->nullable();
            $table->boolean('scope_rewrite_keeps_sharing')->default(false);
            $table->unsignedInteger('scope_rewrite_deferrals')->default(0);
            $table->string('scope_rewrite_failed_reason')->nullable();
        });
        if ($isSqlite) {
            // Inline references let SQLite add nullable columns without recreating the sources table.
            DB::statement('ALTER TABLE sources ADD COLUMN scope_rewrite_company_id VARCHAR REFERENCES companies(id) ON DELETE RESTRICT');
            DB::statement('ALTER TABLE sources ADD COLUMN scope_rewrite_product_id VARCHAR REFERENCES products(id) ON DELETE RESTRICT');
        }

        Schema::table('sources', static function (Blueprint $table): void {
            $table->index('scope_rewrite_company_id');
            $table->index('scope_rewrite_product_id');
        });
        (new BrainPerimeterViewsService)->create(withSourceMoves: true);
    }

    public function down(): void
    {
        if (DB::table('sources')->whereNotNull('scope_rewrite_id')->exists()) {
            throw new RuntimeException('Complete queued source moves before rolling back their perimeter guard.');
        }

        (new BrainPerimeterViewsService)->create();
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('sources', static function (Blueprint $table): void {
                $table->dropForeign(['scope_rewrite_company_id']);
                $table->dropForeign(['scope_rewrite_product_id']);
            });
        }

        Schema::table('sources', static function (Blueprint $table): void {
            $table->dropIndex(['scope_rewrite_company_id']);
            $table->dropIndex(['scope_rewrite_product_id']);
            $table->dropColumn([
                'scope_rewrite_id', 'scope_rewrite_company_id', 'scope_rewrite_product_id',
                'scope_rewrite_actor_id', 'scope_rewrite_keeps_sharing', 'scope_rewrite_deferrals',
                'scope_rewrite_failed_reason',
            ]);
        });
    }
};
