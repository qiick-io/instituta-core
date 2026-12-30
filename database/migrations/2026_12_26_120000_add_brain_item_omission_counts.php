<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Use the existing rollup so daily omission totals contain no credential or person. */
return new class extends Migration
{
    /** MySQL commits each table on its own, so a rerun continues where an interrupted one stopped. */
    public function up(): void
    {
        if (! Schema::hasColumn('contract_calls', 'omitted_item_ids')) {
            Schema::table('contract_calls', function (Blueprint $table): void {
                $table->json('omitted_item_ids')->nullable();
            });
        }
        if (! Schema::hasColumn('brain_item_days', 'omitted_hits')) {
            Schema::table('brain_item_days', function (Blueprint $table): void {
                $table->unsignedBigInteger('omitted_hits')->default(0);
            });
        }
    }

    public function down(): void
    {
        Schema::table('brain_item_days', function (Blueprint $table): void {
            $table->dropColumn('omitted_hits');
        });
        Schema::table('contract_calls', function (Blueprint $table): void {
            $table->dropColumn('omitted_item_ids');
        });
    }
};
