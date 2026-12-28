<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;

/**
 * laravel-audit 1.0.0-rc.14 adds `activity_log.retention_digest` and the `audit_chain_evidence` table, then
 * records checkpoints for the sealed rows already stored. Instituta owns the activity table and does not load
 * the package's migrations, so it runs that one here. The schema steps are additive and skip what exists. The
 * backfill commits in one transaction, and from rc.15 a rerun after it committed only verifies the evidence.
 * Not named `_create_`: instituta:check replays create migrations, and this one reads and writes the live chain.
 */
return new class extends Migration
{
    public function up(): void
    {
        (require base_path('vendor/qiick/laravel-audit/database/migrations/2026_12_27_000000_create_audit_chain_evidence_table.php'))->up();
    }

    public function down(): void
    {
        // The evidence protects retained entries. An earlier release ignores the column and the table.
    }
};
