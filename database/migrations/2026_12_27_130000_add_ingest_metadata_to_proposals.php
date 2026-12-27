<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How the text of an uploaded document was extracted (format, size, pages, extractor version). It waits on the
 * proposal until publication and then stays on the revision, so a better extractor can find what to redo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table): void {
            $table->json('ingest_metadata')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table): void {
            $table->dropColumn('ingest_metadata');
        });
    }
};
