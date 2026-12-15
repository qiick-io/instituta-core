<?php

declare(strict_types=1);

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\User;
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
            ->where('keys.0.display_prefix', 'ins_test_dogfood1')
            ->where('keys.0.revoked', false));
});

it('includes the perimeter name on each api key row so the list is not scope_type only', function (): void {
    $seed = keysSeed();

    $this->actingAs($seed['user'])
        ->get(route('api-keys.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/api-keys')
            ->where('keys.0.scope_type', 'organisation')
            ->where('keys.0.scope_name', 'Keys Org'));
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
    $selection = ['principal' => 'agent', 'role' => 'member', 'max_visibility' => $visibility, 'scopes' => ['brain:write']];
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
