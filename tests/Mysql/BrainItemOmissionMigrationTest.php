<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

afterEach(fn () => migrateAgainAfterwards());

it('continues the omission counts after an upgrade that stopped between the two tables', function (): void {
    Schema::table('brain_item_days', static fn ($table) => $table->dropColumn('omitted_hits'));
    $migration = require database_path('migrations/2026_12_26_120000_add_brain_item_omission_counts.php');

    $migration->up();

    expect(Schema::hasColumn('contract_calls', 'omitted_item_ids'))->toBeTrue()
        ->and(Schema::hasColumn('brain_item_days', 'omitted_hits'))->toBeTrue();
});
