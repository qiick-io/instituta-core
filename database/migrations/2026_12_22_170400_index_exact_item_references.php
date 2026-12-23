<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lets a read by path find its candidates before the perimeter is evaluated (#753). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('item_revisions', fn (Blueprint $table) => $table->index(['organisation_id', 'path'], 'item_revisions_organisation_path_index'));
        Schema::table('item_aliases', fn (Blueprint $table) => $table->index(['organisation_id', 'path'], 'item_aliases_organisation_path_index'));
    }

    public function down(): void
    {
        Schema::table('item_aliases', fn (Blueprint $table) => $table->dropIndex('item_aliases_organisation_path_index'));
        Schema::table('item_revisions', fn (Blueprint $table) => $table->dropIndex('item_revisions_organisation_path_index'));
    }
};
