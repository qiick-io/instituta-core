<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lets the review page stop an ordered scope and status scan once it has enough visible rows. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table): void {
            $table->index(['scope_type', 'scope_id', 'status', 'created_at', 'id'], 'proposals_review_page_index');
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table): void {
            $table->dropIndex('proposals_review_page_index');
        });
    }
};
