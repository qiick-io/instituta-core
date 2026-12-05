<?php

declare(strict_types=1);

use App\Brain\Database\BrainPerimeterViewsBuilder;
use Illuminate\Database\Migrations\Migration;

/**
 * Recreate brain perimeter candidate views on databases that already ran the
 * create migration before candidates were folded in. Idempotent drop-then-create
 * through BrainPerimeterViewsBuilder; fresh installs also re-run create harmlessly.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new BrainPerimeterViewsBuilder)->create();
    }

    public function down(): void
    {
        // Leave brain_perimeter_records so a rollback of this step alone does not
        // remove the union the previous create migration installed.
        (new BrainPerimeterViewsBuilder)->dropCandidates();
    }
};
