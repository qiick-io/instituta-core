<?php

declare(strict_types=1);

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\PermissionEnum;
use App\Models\Company;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Role;
use App\Models\Source;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\GlobalSearchService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;

/**
 * @return list<string>
 */
function globalSearchLabels(array $answer, string $type): array
{
    foreach ($answer['groups'] as $group) {
        if ($group['type'] === $type) {
            return array_column($group['items'], 'label');
        }
    }

    return [];
}

/**
 * A custom role with the given permissions, assigned to the user in the organisation (no extra perimeter).
 *
 * @param  list<PermissionEnum>  $permissions
 */
function globalSearchGrantPermissions(User $user, string $organisationId, array $permissions): User
{
    $role = Role::query()->firstOrCreate(['name' => 'palette-'.$user->id, 'guard_name' => 'web', 'organisation_id' => null]);
    $role->syncPermissions(array_map(static fn (PermissionEnum $permission): string => $permission->value, $permissions));

    return assignOrganisationRole($user, $role, $organisationId, withPerimeter: false)->fresh();
}

/**
 * A user whose only tie is a person principal in the organisation.
 *
 * @param  array<string, mixed>  $attributes
 */
function globalSearchMemberOf(string $organisationId, array $attributes): User
{
    $member = User::factory()->create($attributes);
    Principal::factory()->create(['organisation_id' => $organisationId, 'user_id' => $member->id, 'type' => 'person']);

    return $member;
}

/**
 * @return array{user: User, itemA: Item, itemB: Item}
 */
function globalSearchSeed(): array
{
    $user = User::factory()->create([
        'first_name' => 'Searcher',
        'last_name' => 'Owner',
        'username' => 'searcher',
        'email' => 'searcher@example.com',
    ]);
    $orgA = Organisation::factory()->create(['name' => 'Org A']);
    $orgB = Organisation::factory()->create(['name' => 'Org B']);
    $companyA = Company::factory()->create(['organisation_id' => $orgA->id]);
    $companyB = Company::factory()->create(['organisation_id' => $orgB->id]);
    $productA = Product::factory()->create(['company_id' => $companyA->id]);
    $productB = Product::factory()->create(['company_id' => $companyB->id]);
    $sourceA = Source::factory()->create([
        'organisation_id' => $orgA->id,
        'company_id' => $companyA->id,
        'product_id' => $productA->id,
    ]);
    $sourceB = Source::factory()->create([
        'organisation_id' => $orgB->id,
        'company_id' => $companyB->id,
        'product_id' => $productB->id,
    ]);

    $principal = Principal::factory()->create([
        'organisation_id' => $orgA->id,
        'user_id' => $user->id,
        'type' => 'person',
    ]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $orgA->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    $itemA = Item::factory()->create([
        'organisation_id' => $orgA->id,
        'company_id' => $companyA->id,
        'product_id' => $productA->id,
        'source_id' => $sourceA->id,
        'title' => 'Billing rules',
        'area' => 'rules',
        'visibility' => VisibilityEnum::Internal,
    ]);
    $itemB = Item::factory()->create([
        'organisation_id' => $orgB->id,
        'company_id' => $companyB->id,
        'product_id' => $productB->id,
        'source_id' => $sourceB->id,
        'title' => 'Billing secrets',
        'area' => 'rules',
        'visibility' => VisibilityEnum::Internal,
    ]);

    return compact('user', 'itemA', 'itemB');
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

it('finds brain item titles inside the session perimeter only', function () {
    $seed = globalSearchSeed();

    $answer = $this->actingAs($seed['user'])
        ->getJson(route('search', ['query' => 'billing']))
        ->assertOk()
        ->json();

    expect(globalSearchLabels($answer, 'items'))->toBe(['Billing rules'])
        ->and($answer['groups'][0]['items'][0]['url'])
        ->toBe(route('explorer.show', ['item' => $seed['itemA']->id], false))
        ->and($answer['groups'][0]['items'][0])->not->toHaveKey('body')
        ->and($answer['groups'][0]['items'][0])->not->toHaveKey('summary');
});

it('never returns items from another organisation', function () {
    $seed = globalSearchSeed();

    $answer = $this->actingAs($seed['user'])
        ->getJson(route('search', ['query' => 'secrets']))
        ->assertOk()
        ->json();

    expect(globalSearchLabels($answer, 'items'))->toBe([]);
});

it('caps each group', function () {
    $seed = globalSearchSeed();

    Item::factory()->count(GlobalSearchService::LIMIT_PER_GROUP + 2)->create([
        'organisation_id' => $seed['itemA']->organisation_id,
        'company_id' => $seed['itemA']->company_id,
        'product_id' => $seed['itemA']->product_id,
        'source_id' => $seed['itemA']->source_id,
        'title' => 'Palette item match',
        'visibility' => VisibilityEnum::Internal,
    ]);

    $answer = $this->actingAs($seed['user'])
        ->getJson(route('search', ['query' => 'Palette']))
        ->assertOk()
        ->json();

    expect(globalSearchLabels($answer, 'items'))
        ->toHaveCount(GlobalSearchService::LIMIT_PER_GROUP);
});

it('needs two characters and a signed-in user', function () {
    $seed = globalSearchSeed();

    $this->actingAs($seed['user'])
        ->getJson(route('search', ['query' => 'a']))
        ->assertUnprocessable();

    auth()->logout();

    $this->getJson(route('search', ['query' => 'billing']))
        ->assertUnauthorized();
});

it('returns users only to who may list them', function () {
    $seed = globalSearchSeed();
    // A member of the searcher's organisation: Users and the palette list only those (#434).
    globalSearchMemberOf($seed['itemA']->organisation_id, [
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada@example.com',
    ]);
    // A user of the other organisation only, never found from A (#434).
    globalSearchMemberOf($seed['itemB']->organisation_id, ['first_name' => 'Ada', 'last_name' => 'Outsider', 'email' => 'ada@b.example']);

    $withoutPermission = $this->actingAs($seed['user'])
        ->getJson(route('search', ['query' => 'ada']))
        ->assertOk()
        ->json();

    expect(globalSearchLabels($withoutPermission, 'users'))->toBe([]);

    $adminRole = Role::query()->firstOrCreate(['name' => 'admin', 'guard_name' => 'web', 'organisation_id' => null]);
    $adminRole->givePermissionTo(PermissionEnum::CanShowUsers->value);
    assignOrganisationRole(
        $seed['user'],
        $adminRole,
        $seed['itemA']->organisation_id,
        withPerimeter: false,
    );

    $withPermission = $this->actingAs($seed['user']->fresh())
        ->getJson(route('search', ['query' => 'ada']))
        ->assertOk()
        ->json();

    expect(globalSearchLabels($withPermission, 'users'))->toBe(['Ada Lovelace']);
});

it('puts a title that starts with the query first, then one with a word that starts with it', function () {
    $seed = globalSearchSeed();

    foreach (['Asset store', 'Reset tools', 'Big set', 'Settings hub'] as $title) {
        Item::factory()->create([
            'organisation_id' => $seed['itemA']->organisation_id,
            'company_id' => $seed['itemA']->company_id,
            'product_id' => $seed['itemA']->product_id,
            'source_id' => $seed['itemA']->source_id,
            'title' => $title,
            'visibility' => VisibilityEnum::Internal,
        ]);
    }

    $answer = $this->actingAs($seed['user'])->getJson(route('search', ['query' => 'SET']))->assertOk()->json();

    expect(globalSearchLabels($answer, 'items'))->toBe(['Settings hub', 'Big set', 'Asset store', 'Reset tools']);
});

it('answers only the display fields of every result group', function () {
    $seed = globalSearchSeed();
    $organisationId = $seed['itemA']->organisation_id;
    $user = globalSearchGrantPermissions($seed['user'], $organisationId, [PermissionEnum::CanShowUsers, PermissionEnum::CanShowGroups, PermissionEnum::CanShowRoles]);
    $seed['itemA']->update(['title' => 'Zed rules']);
    Company::factory()->client()->create(['organisation_id' => $organisationId, 'name' => 'Zed client']);
    globalSearchMemberOf($organisationId, ['first_name' => 'Zed', 'last_name' => 'Zulu', 'email' => 'zed@example.com']);
    UserGroup::factory()->create(['name' => 'Zed team', 'organisation_id' => $organisationId]);
    Role::query()->create(['name' => 'zed-reviewer', 'guard_name' => 'web', 'organisation_id' => null]);

    $answer = $this->actingAs($user)->getJson(route('search', ['query' => 'zed']))->assertOk()->json();

    expect(array_column($answer['groups'], 'type'))->toBe(['items', 'clients', 'users', 'groups', 'roles']);

    foreach ($answer['groups'] as $group) {
        expect(array_keys($group))->toBe(['type', 'items']);

        foreach ($group['items'] as $item) {
            expect(array_keys($item))->toBe(['id', 'label', 'description', 'url']);
        }
    }
});

it('returns nothing to a user without a perimeter or any permission', function () {
    globalSearchSeed();

    $answer = $this->actingAs(User::factory()->create())->getJson(route('search', ['query' => 'billing']))->assertOk()->json();

    expect($answer['groups'])->toBe([]);
});

it('lists only the groups of the current team, never another organisation\'s or the instance group', function () {
    $seed = globalSearchSeed();
    $organisationId = $seed['itemA']->organisation_id;
    $user = globalSearchGrantPermissions($seed['user'], $organisationId, [PermissionEnum::CanShowGroups]);
    UserGroup::factory()->create(['name' => 'Ops here', 'organisation_id' => $organisationId]);
    UserGroup::factory()->create(['name' => 'Ops there', 'organisation_id' => $seed['itemB']->organisation_id]);
    UserGroup::factory()->create(['name' => 'Ops instance', 'is_instance' => true, 'organisation_id' => null]);

    $answer = $this->actingAs($user)->getJson(route('search', ['query' => 'ops']))->assertOk()->json();

    expect(globalSearchLabels($answer, 'groups'))->toBe(['Ops here']);
});

it('returns roles only to who may list them', function () {
    $seed = globalSearchSeed();
    Role::query()->create(['name' => 'release-managers', 'guard_name' => 'web', 'organisation_id' => null]);

    expect(globalSearchLabels($this->actingAs($seed['user'])->getJson(route('search', ['query' => 'release']))->json(), 'roles'))->toBe([]);

    $user = globalSearchGrantPermissions($seed['user'], $seed['itemA']->organisation_id, [PermissionEnum::CanShowRoles]);

    expect(globalSearchLabels($this->actingAs($user)->getJson(route('search', ['query' => 'release']))->json(), 'roles'))->toBe(['release-managers']);
});

it('finds the clients of the organisation the user owns, never another organisation\'s', function () {
    $seed = globalSearchSeed();
    Company::factory()->client()->create(['organisation_id' => $seed['itemA']->organisation_id, 'name' => 'Acme here']);
    Company::factory()->client()->create(['organisation_id' => $seed['itemB']->organisation_id, 'name' => 'Acme there']);
    $answer = $this->actingAs($seed['user'])->getJson(route('search', ['query' => 'acme']))->assertOk()->json();

    expect(globalSearchLabels($answer, 'clients'))->toBe(['Acme here']);

    // A member of the same organisation, not its owner, does not reach Clients.
    $member = User::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $seed['itemA']->organisation_id, 'user_id' => $member->id, 'type' => 'person']);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $seed['itemA']->organisation_id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    expect(globalSearchLabels($this->actingAs($member)->getJson(route('search', ['query' => 'acme']))->json(), 'clients'))->toBe([]);
});

it('drops items and clients when the grant expires', function () {
    $seed = globalSearchSeed();
    Company::factory()->client()->create(['organisation_id' => $seed['itemA']->organisation_id, 'name' => 'Billing client']);
    DB::table('resource_grants')->update(['expires_at' => now()->subMinute()]);

    $answer = $this->actingAs($seed['user'])->getJson(route('search', ['query' => 'billing']))->assertOk()->json();

    expect($answer['groups'])->toBe([]);
});

it('throttles the search', function () {
    $seed = globalSearchSeed();

    for ($request = 0; $request < 60; $request++) {
        $this->actingAs($seed['user'])->getJson(route('search', ['query' => 'billing']))->assertOk();
    }

    $this->actingAs($seed['user'])->getJson(route('search', ['query' => 'billing']))->assertTooManyRequests();
});

it('finds users as Users lists them: members of the organisation only, inactive ones and usernames included', function () {
    $seed = globalSearchSeed();
    $user = globalSearchGrantPermissions($seed['user'], $seed['itemA']->organisation_id, [PermissionEnum::CanShowUsers]);
    globalSearchMemberOf($seed['itemA']->organisation_id, ['first_name' => 'Iris', 'last_name' => 'Here', 'email' => 'iris@a.example', 'is_active' => false]);
    globalSearchMemberOf($seed['itemA']->organisation_id, ['first_name' => 'Noel', 'last_name' => 'Here', 'username' => 'irisfan', 'email' => 'noel@a.example']);
    $outsider = globalSearchMemberOf($seed['itemB']->organisation_id, ['first_name' => 'Iris', 'last_name' => 'There', 'email' => 'iris@b.example']);

    $answer = $this->actingAs($user)->getJson(route('search', ['query' => 'iris']))->assertOk()->json();

    expect(globalSearchLabels($answer, 'users'))->toBe(['Iris Here', 'Noel Here'])
        ->and(json_encode($answer))->not->toContain('iris@b.example')
        ->and(json_encode($answer))->not->toContain($outsider->public_id);

    // The instance super-admin sees every organisation's users.
    $this->seed(RoleSeeder::class);
    $superAdmin = grantInstanceSuperAdmin(User::factory()->create());
    $everyone = $this->actingAs($superAdmin)->getJson(route('search', ['query' => 'iris']))->assertOk()->json();

    expect(globalSearchLabels($everyone, 'users'))->toContain('Iris There');
});

it('finds roles as Roles lists them: global roles and the organisation\'s, never another organisation\'s', function () {
    $seed = globalSearchSeed();
    $user = globalSearchGrantPermissions($seed['user'], $seed['itemA']->organisation_id, [PermissionEnum::CanShowRoles]);
    Role::query()->create(['name' => 'audit-global', 'guard_name' => 'web', 'organisation_id' => null]);
    Role::query()->create(['name' => 'audit-here', 'guard_name' => 'web', 'organisation_id' => $seed['itemA']->organisation_id]);
    Role::query()->create(['name' => 'audit-there', 'guard_name' => 'web', 'organisation_id' => $seed['itemB']->organisation_id]);

    $answer = $this->actingAs($user)->getJson(route('search', ['query' => 'audit']))->assertOk()->json();

    expect(globalSearchLabels($answer, 'roles'))->toBe(['audit-global', 'audit-here']);
});

it('finds groups by name or description, as Groups searches them', function () {
    $seed = globalSearchSeed();
    $user = globalSearchGrantPermissions($seed['user'], $seed['itemA']->organisation_id, [PermissionEnum::CanShowGroups]);
    UserGroup::factory()->create(['name' => 'Night shift', 'description' => 'Handles escalations', 'organisation_id' => $seed['itemA']->organisation_id]);

    $answer = $this->actingAs($user)->getJson(route('search', ['query' => 'escalat']))->assertOk()->json();

    expect(globalSearchLabels($answer, 'groups'))->toBe(['Night shift']);
});
