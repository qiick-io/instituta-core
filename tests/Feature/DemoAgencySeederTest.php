<?php

declare(strict_types=1);

use App\Brain\Enums\ScopeTypeEnum;
use App\Models\Company;
use App\Models\ContractCall;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\User;
use App\Services\BrainRequestScopeService;
use Database\Seeders\DemoAgencySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The demo agency for screenshots and demos (#323) seeds a working, fictional brain.
 */
it('seeds Northwind Studio with clients, brains, a review inbox and real agent calls', function (): void {
    Storage::fake('local');
    $this->withoutVite();

    $this->seed(DemoAgencySeeder::class);

    expect(Company::query()->where('kind', 'client')->count())->toBe(3)
        ->and(Product::query()->count())->toBe(7)
        ->and(Item::query()->where('stable_key', 'rules/coding')->count())->toBe(4)
        ->and(Item::query()->where('type', 'image')->count())->toBe(1)
        ->and(Proposal::query()->count())->toBe(3)
        ->and(GapReport::query()->count())->toBe(1)
        ->and(ContractCall::query()->distinct()->pluck('tool_or_endpoint')->all())->toContain('instituta_search', 'instituta_get', 'instituta_outline');

    // instituta_context needs keyword search; MySQL/MariaDB answer 501 and never audit it (#313).
    if (in_array(DB::connection()->getDriverName(), ['sqlite', 'pgsql'], true)) {
        expect(ContractCall::query()->distinct()->pluck('tool_or_endpoint')->all())->toContain('instituta_context');
    }

    $this->actingAs(User::query()->where('email', DemoAgencySeeder::OWNER_EMAIL)->firstOrFail())
        ->get(route('explorer.show', 'rules/coding'))
        ->assertOk();
    // Marketing (#334) reads brand, style and the glossary, never the rules.
    $marketer = User::query()->where('email', 'giulia@northwind.example')->firstOrFail();
    $this->actingAs($marketer)->get(route('explorer.show', 'rules/coding'))->assertNotFound();
    $principal = $marketer->principals()->sole();
    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $principal->organisation_id);
    expect($perimeter->areas)->toBe(['brand', 'style', 'glossary'])
        ->and(Item::query()->withinPerimeter($perimeter)->distinct()->pluck('area')->sort()->values()->all())->toBe(['glossary', 'style']);
});

it('stores nothing when the demo files are outside the import location', function (): void {
    config(['instituta.ingest.local_source_roots' => []]);

    expect(fn () => $this->seed(DemoAgencySeeder::class))->toThrow(InvalidArgumentException::class)
        ->and(User::query()->count())->toBe(0)
        ->and(Company::query()->count())->toBe(0);
});
