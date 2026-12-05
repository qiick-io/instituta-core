<?php

declare(strict_types=1);

use App\Services\Authorization\BrainPerimeterViewsService;
use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

/**
 * A beta database that already ran create_brain_perimeter_views before candidates
 * were folded in has the union but not the brain_*_candidates views. instituta:check
 * must fail with the migrate:fresh --drop-views reset path (no additive migration).
 */
it('fails instituta:check with a clear reset path when candidate views are missing', function (): void {
    expect(Schema::getColumns('brain_perimeter_records'))->not->toBeEmpty();

    (new BrainPerimeterViewsService)->dropCandidates();

    foreach (app(BrainResourceRegistryService::class)->candidateTables() as $view) {
        expect(Schema::getColumns($view))->toBeEmpty();
    }

    expect(Artisan::call('instituta:check'))->toBe(1);

    $output = Artisan::output();

    expect($output)->toContain('Candidate view [brain_items_candidates]')
        ->and($output)->toContain('migrate:fresh --drop-views')
        ->and($output)->toContain('instituta:setup-link');
});

it('passes instituta:check on a fresh migrated database', function (): void {
    $this->artisan('instituta:check')->assertSuccessful();
});
