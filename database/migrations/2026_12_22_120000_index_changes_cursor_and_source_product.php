<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Index the change cursor and the lightweight product check for source visibility. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('item_changes', function (Blueprint $table): void {
            $table->index(['organisation_id', 'id']);
        });
        Schema::table('items', function (Blueprint $table): void {
            $table->index(['source_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::table('item_changes', function (Blueprint $table): void {
            $table->dropIndex(['organisation_id', 'id']);
        });
        Schema::table('items', function (Blueprint $table): void {
            $table->dropIndex(['source_id', 'product_id']);
        });
    }
};
