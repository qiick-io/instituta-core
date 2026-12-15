<?php

declare(strict_types=1);

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\User;
use App\Services\SessionPerimeterService;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia as Assert;

function keysSeed(): array
{
    $user = User::factory()->create();
    $org = Organisation::factory()->create(['name' => 'Keys Org']);
    $principal = Principal::factory()->create([
        'organisation_id' => $org->id,
        'user_id' => $user->id,
        'type' => 'person',
        'name' => $user->name,
    ]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    ApiKey::factory()->create([
        'name' => 'dogfood',
        'owner_principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Owner,
        'key_prefix' => 'ins_test_dogfood1',
    ]);

    return compact('user', 'principal');
}

beforeEach(function (): void {
    $this->withoutVite();
});

it('lists api keys for an owner', function (): void {
    $seed = keysSeed();

    $this->actingAs($seed['user'])
        ->get(route('api-keys.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/api-keys')
            ->where('is_owner', true)
            ->has('keys', 1)
            ->where('keys.0.name', 'dogfood')
            ->where('keys.0.scope_name', 'Keys Org')
            ->where('keys.0.display_prefix', 'ins_test_dogfood1')
            ->where('keys.0.revoked', false));
});

it('hides keys from non-owners', function (): void {
    $user = User::factory()->create();
    $org = Organisation::factory()->create();
    $principal = Principal::factory()->create([
        'organisation_id' => $org->id,
        'user_id' => $user->id,
        'type' => 'person',
    ]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Internal,
    ]);

    $this->actingAs($user)
        ->get(route('api-keys.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/api-keys')
            ->where('is_owner', false)
            ->has('keys', 0));
});

it('requires authentication for keys', function (): void {
    $this->get(route('api-keys.index'))->assertRedirect();
});

it('previews proposal access from the selected scope and role without issuing an agent key', function (string $visibility): void {
    $seed = keysSeed();
    $selection = ['scope_type' => 'organisation', 'scope_id' => $seed['principal']->organisation_id, 'principal' => 'agent', 'role' => 'member', 'max_visibility' => $visibility, 'scopes' => ['brain:write']];
    $this->actingAs($seed['user'])->getJson(route('api-keys.effective-access', $selection))
        ->assertOk()
        ->assertHeaderContains('Cache-Control', 'no-store')
        ->assertJsonPath('can', fn (string $summary): bool => str_contains($summary, 'open or edit its change proposals'))
        ->assertJsonPath('cannot', 'It cannot approve proposals, change settings or act as you.');

    $this->getJson(route('api-keys.effective-access', [...$selection, 'role' => 'guest']))
        ->assertOk()
        ->assertJsonPath('cannot', 'It cannot open or approve proposals, change settings or act as you.');

    expect(ApiKey::query()->count())->toBe(1)
        ->and(Principal::query()->where('type', 'agent')->exists())->toBeFalse();
})->with(['internal', 'public']);

it('issues a key in another owned company without changing the header scope', function (): void {
    $seed = keysSeed();
    $organisationId = $seed['principal']->organisation_id;
    $header = Company::factory()->create(['organisation_id' => $organisationId]);
    $target = Company::factory()->create(['organisation_id' => $organisationId, 'name' => 'Chosen company']);
    $session = [
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'company',
        SessionPerimeterService::SESSION_SCOPE_ID => $header->id,
    ];

    $this->actingAs($seed['user'])->withSession($session)
        ->post(route('api-keys.store'), [
            'scope_type' => 'company', 'scope_id' => $target->id,
            'name' => 'Company agent', 'principal' => 'agent', 'agent_name' => 'Bot',
            'role' => 'member', 'max_visibility' => 'internal', 'can_write' => true,
            'expires_at' => now()->addDay()->toIso8601String(),
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionHasAll($session)
        ->assertRedirect(route('api-keys.index'));

    $key = ApiKey::query()->where('name', 'Company agent')->sole();
    expect($key->scope_type)->toBe(ScopeTypeEnum::Company)
        ->and($key->scope_id)->toBe($target->id)
        ->and(brainGrantsFor($key->owner_principal_id)->sole()->scopeId)->toBe($target->id);
});

it('excludes and refuses scopes outside the owner grant', function (): void {
    $organisation = Organisation::factory()->create();
    $principal = Principal::factory()->for($organisation)->create();
    $owned = Company::factory()->for($organisation)->create();
    $other = Company::factory()->for($organisation)->create();
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => 'company', 'scope_id' => $owned->id], isOwner: true);
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => 'company', 'scope_id' => $other->id]);
    $this->actingAs($principal->user)->get(route('api-keys.index'))
        ->assertInertia(fn (Assert $page) => $page->has('creationScopes', 1)
            ->where('creationScopes.0.scope_id', $owned->id));

    $selection = ['scope_type' => 'company', 'scope_id' => $other->id];
    $this->getJson(route('api-keys.scope-options', $selection))
        ->assertUnprocessable()->assertJsonValidationErrors('scope_id');
    $this->getJson(route('api-keys.effective-access', [
        ...$selection, 'principal' => 'me', 'role' => 'member', 'max_visibility' => 'internal',
    ]))->assertUnprocessable()->assertJsonValidationErrors('scope_id');

    $fields = ['name' => 'Denied', 'principal' => 'me', 'role' => 'member', 'max_visibility' => 'internal', 'expires_at' => now()->addDay()->toIso8601String()];
    $this->postJson(route('api-keys.store'), [...$fields, ...$selection])
        ->assertUnprocessable()->assertJsonValidationErrors('scope_id');
    $this->postJson(route('api-keys.store'), [...$fields, ...$selection, 'scope_id' => fake()->uuid()])
        ->assertUnprocessable()->assertJsonValidationErrors('scope_id');
    $this->postJson(route('api-keys.store'), $fields)
        ->assertUnprocessable()->assertJsonValidationErrors(['scope_type', 'scope_id']);
    expect(ApiKey::query()->count())->toBe(0);
});

it('loads the chosen scope limits and refuses native publication without delegation there', function (): void {
    $organisation = Organisation::factory()->create();
    $principal = Principal::factory()->for($organisation)->create();
    $header = Company::factory()->for($organisation)->create();
    $target = Company::factory()->for($organisation)->create();
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => 'company', 'scope_id' => $header->id], isOwner: true);
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => 'company', 'scope_id' => $target->id, 'areas' => ['rules']], isOwner: true);
    $this->actingAs($principal->user)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'company',
        SessionPerimeterService::SESSION_SCOPE_ID => $header->id,
    ]);

    $targetScope = ['scope_type' => 'company', 'scope_id' => $target->id];
    $this->getJson(route('api-keys.scope-options', [...$targetScope, 'scope_id' => $header->id]))
        ->assertOk()->assertJsonPath('canIssuePublishKey', true);
    $this->getJson(route('api-keys.scope-options', $targetScope))
        ->assertOk()
        ->assertJsonPath('areaOptions', ['rules'])
        ->assertJsonPath('canIssueWriteKey', true)
        ->assertJsonPath('canIssuePublishKey', false)
        ->assertJsonPath('canIssueDeleteKey', false);

    $fields = [
        ...$targetScope, 'name' => 'Publisher', 'principal' => 'agent', 'agent_name' => 'Publisher',
        'role' => 'member', 'max_visibility' => 'internal', 'can_write' => true,
        'expires_at' => now()->addDay()->toIso8601String(),
    ];
    $this->postJson(route('api-keys.store'), [...$fields, 'areas' => ['elsewhere']])
        ->assertUnprocessable()->assertJsonValidationErrors('areas.0');
    $this->from(route('api-keys.index'))->post(route('api-keys.store'), [...$fields, 'can_publish' => true])
        ->assertSessionHasErrors(['scopes' => 'The key creator cannot delegate brain-publish:write in this scope.']);

    expect(ApiKey::query()->count())->toBe(0)
        ->and(Principal::query()->where('type', 'agent')->exists())->toBeFalse();
});

it('uses the owner grant limits for a personal key when a wider member grant also covers the scope', function (): void {
    $organisation = Organisation::factory()->create();
    $principal = Principal::factory()->for($organisation)->create();
    $company = Company::factory()->for($organisation)->create();
    $scope = ['scope_type' => 'company', 'scope_id' => $company->id];
    createBrainGrant([...$scope, 'principal_id' => $principal->id]);
    createBrainGrant([...$scope, 'principal_id' => $principal->id, 'areas' => ['rules']], isOwner: true);

    $this->actingAs($principal->user)->post(route('api-keys.store'), [
        ...$scope, 'name' => 'Personal key', 'principal' => 'me', 'role' => 'member',
        'max_visibility' => 'internal', 'expires_at' => now()->addDay()->toIso8601String(),
    ])->assertSessionHasNoErrors();

    expect(ApiKey::query()->sole()->areas)->toBe(['rules']);
});

it('issues a product key within an area-limited organisation grant', function (): void {
    $organisation = Organisation::factory()->create();
    $principal = Principal::factory()->for($organisation)->create();
    $company = Company::factory()->for($organisation)->create();
    $product = Product::factory()->for($company)->create();
    createBrainGrant(['principal_id' => $principal->id, 'areas' => ['rules', 'decisions']], isOwner: true);

    $scope = ['scope_type' => 'product', 'scope_id' => $product->id];
    $fields = [
        ...$scope, 'name' => 'Product key', 'principal' => 'me', 'role' => 'member',
        'max_visibility' => 'internal', 'expires_at' => now()->addDay()->toIso8601String(),
    ];
    $this->actingAs($principal->user)->getJson(route('api-keys.scope-options', $scope))
        ->assertOk()->assertJsonPath('areaOptions', ['rules', 'decisions']);
    $this->postJson(route('api-keys.store'), [...$fields, 'areas' => ['outside']])
        ->assertUnprocessable()->assertJsonValidationErrors('areas.0');
    $this->post(route('api-keys.store'), [...$fields, 'areas' => ['rules']])
        ->assertSessionHasNoErrors();

    $key = ApiKey::query()->sole();
    expect($key->scope_type)->toBe(ScopeTypeEnum::Product)
        ->and($key->scope_id)->toBe($product->id)
        ->and($key->areas)->toBe(['rules']);

});

it('lists a product key with its scope name and uses a readable label if the scope is gone', function (): void {
    $seed = keysSeed();
    $company = Company::factory()->create(['organisation_id' => $seed['principal']->organisation_id]);
    $product = Product::factory()->for($company)->create(['name' => 'Product scope']);
    $key = ApiKey::factory()->create([
        'owner_principal_id' => $seed['principal']->id,
        'scope_type' => ScopeTypeEnum::Product,
        'scope_id' => $product->id,
    ]);

    $this->actingAs($seed['user'])->get(route('api-keys.index'))
        ->assertInertia(fn (Assert $page) => $page->has('keys', 2)
            ->where('keys', fn (Collection $keys): bool => $keys->firstWhere('id', $key->id)['scope_name'] === $product->name));

    $product->delete();

    $this->get(route('api-keys.index'))
        ->assertInertia(fn (Assert $page) => $page->has('keys', 2)
            ->where('keys', fn (Collection $keys): bool => $keys->firstWhere('id', $key->id)['scope_name'] === 'Unknown scope'));
});

it('refuses visibility above the selected scope grant for a :dataset key', function (string $holder): void {
    $organisation = Organisation::factory()->create();
    $principal = Principal::factory()->for($organisation)->create();
    $company = Company::factory()->for($organisation)->create();
    createBrainGrant([
        'principal_id' => $principal->id, 'scope_type' => 'company', 'scope_id' => $company->id,
        'max_visibility' => 'internal',
    ], isOwner: true);

    $this->actingAs($principal->user)->post(route('api-keys.store'), [
        'scope_type' => 'company', 'scope_id' => $company->id,
        'name' => 'Too wide', 'principal' => $holder, 'agent_name' => 'Visibility test',
        'role' => 'member', 'max_visibility' => 'restricted', 'expires_at' => now()->addDay()->toIso8601String(),
    ])->assertSessionHasErrors('max_visibility');

    expect(ApiKey::query()->exists())->toBeFalse()
        ->and(Principal::query()->where('type', 'agent')->exists())->toBeFalse();
})->with(['personal' => 'me', 'agent' => 'agent']);

it('prefers the widest owner grant and otherwise the oldest eligible grant', function (array $companyAreas, array $expected): void {
    $organisation = Organisation::factory()->create();
    $principal = Principal::factory()->for($organisation)->create();
    $company = Company::factory()->for($organisation)->create();
    $scope = ['scope_type' => 'company', 'scope_id' => $company->id];
    createBrainGrant(['principal_id' => $principal->id, 'areas' => ['rules']], isOwner: true);
    createBrainGrant([...$scope, 'principal_id' => $principal->id, 'areas' => $companyAreas], isOwner: true);

    $this->actingAs($principal->user)->getJson(route('api-keys.scope-options', $scope))
        ->assertOk()->assertJsonPath('areaOptions', $expected);
    $this->post(route('api-keys.store'), [
        ...$scope, 'name' => 'Personal key', 'principal' => 'me', 'role' => 'member',
        'max_visibility' => 'internal', 'expires_at' => now()->addDay()->toIso8601String(),
    ])->assertSessionHasNoErrors();

    expect(ApiKey::query()->sole()->areas)->toBe($expected);
})->with([
    'newer grant covers more' => [['rules', 'decisions'], ['rules', 'decisions']],
    'grants cover different areas' => [['decisions'], ['rules']],
]);
