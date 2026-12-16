<?php

declare(strict_types=1);

use App\Brain\Enums\ScopeTypeEnum;
use App\Models\Company;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\BrainRequestScopeService;
use Illuminate\Support\Facades\DB;

it('matches listing visibility when checking a notification for one proposal', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This parity test exercises the MySQL proposal plan.');
    }

    $organisation = Organisation::factory()->create();
    $company = Company::factory()->for($organisation)->create();
    $product = Product::factory()->for($company)->create(['inherits_from_parent' => true]);
    $principal = Principal::factory()->for($organisation)->create();
    $grant = createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Product,
        'scope_id' => $product->id,
        'areas' => ['rules'],
        'path_prefixes' => ['rules/'],
    ]);
    $perimeter = app(BrainRequestScopeService::class)->fromGrant($principal, $grant);
    $source = Source::factory()->for($organisation)->create();
    Item::factory()->for($source)->restricted()->create(['path' => 'rules/private.md']);
    $proposals = Proposal::factory()->for($organisation)->for($source)
        ->state(['scope_id' => $organisation->id])
        ->createMany([
            ['path' => 'rules/visible.md'],
            ['path' => 'rules/private.md'],
            ['path' => 'rules/design.md', 'area' => 'design'],
            ['path' => 'notes/outside.md'],
        ]);
    $proposals->push(Proposal::factory()->create(['path' => 'rules/foreign.md']));

    $access = app(BrainPerimeterQueryService::class);
    app(BrainPerimeterActorResolverService::class)->forRecipient($principal->user, function () use ($access, $perimeter, $proposals): void {
        $listed = $access->restrict(Proposal::query(), $perimeter)->pluck('id')->all();
        $visible = $proposals->filter(fn (Proposal $proposal): bool => $access->canReadProposal($perimeter, $proposal))->modelKeys();

        expect($visible)->toBe([$proposals->first()->id])->toBe($listed);
    });
});
