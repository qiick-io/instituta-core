<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array TABLES = ['sources', 'items', 'item_revisions', 'item_changes', 'item_aliases'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->uuid('personal_data_consent_id')->nullable();
            });
        }
    }

    /** Preserve the access markers while approval or imported personal data still exists. */
    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (DB::table($name)->whereNotNull('personal_data_consent_id')->exists()) {
                throw new LogicException('Cannot roll back personal data access controls while approvals or protected records exist.');
            }
        }

        foreach (array_reverse(self::TABLES) as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('personal_data_consent_id');
            });
        }
    }
};
