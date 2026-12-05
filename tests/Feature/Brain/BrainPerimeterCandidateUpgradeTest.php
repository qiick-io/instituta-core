<?php

declare(strict_types=1);

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainPerimeterViewsService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\BrainRequestScopeService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A beta database that already ran create_brain_perimeter_views before candidates
 * were folded in has the union but not the brain_*_candidates views. The additive
 * migration must recreate them without migrate:fresh.
 */
it('recreates missing candidate views from the previous union-only schema', function (): void {
    $organisation = Organisation::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);
    $source = Source::factory()->create(['organisation_id' => $organisation->id]);
    $item = Item::factory()->create([
        'organisation_id' => $organisation->id,
        'source_id' => $source->id,
        'area' => 'policy',
        'path' => 'docs/handbook.md',
        'visibility' => VisibilityEnum::Internal,
    ]);

    expect(Schema::getColumns('brain_perimeter_records'))->not->toBeEmpty();

    // Simulate the pre-candidate create migration: union present, candidates gone.
    (new BrainPerimeterViewsService)->dropCandidates();

    foreach (app(BrainResourceRegistryService::class)->candidateTables() as $view) {
        expect(Schema::getColumns($view))->toBeEmpty();
    }

    expect(Artisan::call('instituta:check'))->toBe(1)
        ->and(Artisan::output())->toContain('Candidate view [brain_items_candidates]');

    $this->actingAs($principal->user);
    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $organisation->id);
    expect($perimeter)->not->toBeNull();

    expect(fn () => app(BrainPerimeterQueryService::class)->restrict(Item::query(), $perimeter)->pluck('id')->all())
        ->toThrow(QueryException::class);

    // Replay the additive migration the way instituta:upgrade does: migrate a
    // recorded create without candidates by clearing its batch row first.
    DB::table('migrations')->where('migration', '2026_12_05_190000_add_brain_perimeter_candidate_views')->delete();
    $this->artisan('migrate', [
        '--path' => 'database/migrations/2026_12_05_190000_add_brain_perimeter_candidate_views.php',
        '--force' => true,
    ])->assertSuccessful();

    foreach (app(BrainResourceRegistryService::class)->candidateTables() as $recordType => $view) {
        expect(Schema::getColumns($view))->not->toBeEmpty("missing {$view}");
        expect(DB::table($view)->where('record_type', '!=', $recordType)->count())->toBe(0);
    }

    expect(Artisan::call('instituta:check'))->toBe(0);

    $this->actingAs($principal->user);
    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $organisation->id);
    expect(app(BrainPerimeterQueryService::class)->restrict(Item::query(), $perimeter)->pluck('id')->all())
        ->toEqualCanonicalizing([$item->id]);
});

it('passes instituta:check on a fresh migrated database', function (): void {
    $this->artisan('instituta:check')->assertSuccessful();
});
