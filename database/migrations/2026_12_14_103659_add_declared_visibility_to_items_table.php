<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Preserve legacy restrictions until a source is read again and its declarations are known. */
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table): void {
            $table->string('declared_visibility', 16)->nullable();
        });

        DB::transaction(function (): void {
            DB::table('items')->whereNotExists(fn (Builder $sources) => $sources->selectRaw('1')->from('sources')
                ->whereColumn('sources.id', 'items.source_id')
                ->whereColumn('sources.organisation_id', 'items.organisation_id')
                ->whereColumn('sources.default_visibility', 'items.visibility')
                ->where('sources.provider', 'native'))
                ->update(['declared_visibility' => DB::raw('visibility')]);

            foreach (['items', 'item_revisions', 'item_changes', 'item_aliases'] as $table) {
                foreach (['internal' => ['public'], 'restricted' => ['public', 'internal']] as $ceiling => $wider) {
                    DB::table($table)->whereIn('visibility', $wider)
                        ->whereExists(fn (Builder $sources) => $sources->selectRaw('1')->from('sources')
                            ->whereColumn('sources.id', "{$table}.source_id")
                            ->whereColumn('sources.organisation_id', "{$table}.organisation_id")
                            ->where('sources.default_visibility', $ceiling))
                        ->update(['visibility' => $ceiling]);
                }
            }
        });
    }

    /** Keep the narrowed effective values on rollback to avoid reopening restricted content. */
    public function down(): void
    {
        Schema::table('items', fn (Blueprint $table) => $table->dropColumn('declared_visibility'));
    }
};
