<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Repairs databases that recorded the bulk gap migration after it skipped the index. */
return new class extends Migration
{
    private const string RESOLUTION_SOURCE_INDEX = 'gap_reports_resolution_source_id_index';

    public function up(): void
    {
        if (! Schema::hasIndex('gap_reports', self::RESOLUTION_SOURCE_INDEX)) {
            Schema::table('gap_reports', function (Blueprint $table): void {
                $table->index('resolution_source_id', self::RESOLUTION_SOURCE_INDEX);
            });
        }
    }

    public function down(): void
    {
        // The bulk gap migration already requires this index.
    }
};
