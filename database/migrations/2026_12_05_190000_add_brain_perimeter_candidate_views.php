<?php

declare(strict_types=1);

use App\Services\Authorization\BrainPerimeterViewsService;
use Illuminate\Database\Migrations\Migration;

/**
 * Recreate brain perimeter candidate views on databases that already ran the
 * create migration before candidates were folded in. Idempotent drop-then-create
 * through BrainPerimeterViewsService; fresh installs also re-run create harmlessly.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new BrainPerimeterViewsService)->create();
    }

    public function down(): void
    {
        // Leave brain_perimeter_records so a rollback of this step alone does not
        // remove the union the previous create migration installed.
        (new BrainPerimeterViewsService)->dropCandidates();
    }
};
