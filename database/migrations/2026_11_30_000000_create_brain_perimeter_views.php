<?php

declare(strict_types=1);

use App\Services\Authorization\BrainPerimeterViewsService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Named candidate views for each brain record type, plus the multi-type union.
     *
     * Each candidate projects the same keys, boundaries and policy attributes as
     * that branch of brain_perimeter_records so restrict() can authorize one type
     * without materializing the UNION ALL. The union keeps inline SELECTs (not
     * SELECT * FROM candidate views) so SQLite does not nest view expansion until
     * the parser overflows. Product code must never register a candidate that
     * selects another type's rows.
     *
     * SQL lives in BrainPerimeterViewsService so the additive upgrade migration can
     * recreate the same projections on beta databases that already ran this file.
     */
    public function up(): void
    {
        // MySQL's migrate:fresh leaves views unless --drop-views is passed.
        // Recreate our projections after the underlying tables have been rebuilt.
        (new BrainPerimeterViewsService)->create();
    }

    public function down(): void
    {
        (new BrainPerimeterViewsService)->drop();
    }
};
