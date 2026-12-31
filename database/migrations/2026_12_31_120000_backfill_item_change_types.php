<?php

declare(strict_types=1);

use App\Actions\BackfillItemChangeTypesAction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/** Repairs item_changes.type left null by native publication before the publish path copied type. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('item_changes', 'type')) {
            return;
        }

        (new BackfillItemChangeTypesAction)->execute();
    }

    public function down(): void
    {
        //
    }
};
