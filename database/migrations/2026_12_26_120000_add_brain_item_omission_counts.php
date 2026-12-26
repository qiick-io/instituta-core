<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Use the existing rollup so daily omission totals contain no credential or person. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contract_calls', function (Blueprint $table): void {
            $table->json('omitted_item_ids')->nullable();
        });
        Schema::table('brain_item_days', function (Blueprint $table): void {
            $table->unsignedBigInteger('omitted_hits')->default(0);
        });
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
