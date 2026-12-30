<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\EffectivePermissionResolverService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * An agency install with two organisations (#434): Users and Roles show an organisation's admin
 * only its own members and its own roles (plus the global ones), and nothing of the other
 * organisation can be read or changed through them. The instance super-admin sees everything.
 */
beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

/**
 * @return array{organisationA: string, organisationB: string, adminA: User, readerA: User, inactiveA: User, groupMemberA: User, userB: User, groupMemberB: User, roleA: Role, roleB: Role, groupA: UserGroup, groupB: UserGroup}
 */
function twoOrganisations(): array
{
    $organisationB = Organisation::factory()->create()->id;
    $userB = User::factory()->create(['first_name' => 'Bea', 'last_name' => 'Other', 'email' => 'bea@b.example']);
    Principal::factory()->create(['organisation_id' => $organisationB, 'user_id' => $userB->id]);
    $groupMemberB = User::factory()->create(['first_name' => 'Ben', 'last_name' => 'Grouped', 'email' => 'ben@b.example']);
    $groupB = UserGroup::factory()->create(['name' => 'B team', 'organisation_id' => $organisationB]);
    writeGroupFixture($groupB, fn ($write) => $write->addMember($groupB, $groupMemberB, isProvisioning: true));
    $roleB = Role::query()->create(['name' => 'b-auditors', 'guard_name' => 'web', 'organisation_id' => $organisationB]);

    // Organisation A last, so it is the permissions team the requests start from.
    $organisationA = Organisation::factory()->create()->id;
    $adminA = assignOrganisationRole(User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'ada@a.example']), RoleEnum::Admin->value, $organisationA);
    $readerA = assignOrganisationRole(User::factory()->create(['first_name' => 'Rita', 'last_name' => 'Reader', 'email' => 'rita@a.example']), RoleEnum::Reader->value, $organisationA);
    $inactiveA = assignOrganisationRole(User::factory()->create(['first_name' => 'Ivo', 'last_name' => 'Inactive', 'email' => 'ivo@a.example', 'is_active' => false]), RoleEnum::Reader->value, $organisationA);
    $groupMemberA = User::factory()->create(['first_name' => 'Gia', 'last_name' => 'Grouped', 'email' => 'gia@a.example']);
    $groupA = UserGroup::factory()->create(['name' => 'A team', 'organisation_id' => $organisationA]);
    writeGroupFixture($groupA, fn ($write) => $write->addMember($groupA, $groupMemberA, isProvisioning: true));
    $roleA = Role::query()->create(['name' => 'a-auditors', 'guard_name' => 'web', 'organisation_id' => $organisationA]);

    return compact('organisationA', 'organisationB', 'adminA', 'readerA', 'inactiveA', 'groupMemberA', 'userB', 'groupMemberB', 'roleA', 'roleB', 'groupA', 'groupB');
}

/**
 * @return list<string>
 */
function listedEmails(mixed $testCase, User $actor): array
{
    return collect($testCase->actingAs($actor)->getJson(route('users.index', ['per_page' => 100]))->assertOk()->json('data'))
        ->pluck('email')->sort()->values()->all();
}

it('lists only the members of the current organisation, inactive ones included', function (): void {
    $setup = twoOrganisations();

    expect(listedEmails($this, $setup['adminA']))->toBe(['ada@a.example', 'gia@a.example', 'ivo@a.example', 'rita@a.example']);
});

it('denies a reader access to the group inventory', function (): void {
    $reader = assignOrganisationRole(User::factory()->create(), RoleEnum::Reader);

    $this->actingAs($reader)->get(route('groups.index'))->assertForbidden();
    $this->getJson(route('groups.index'))->assertForbidden();
});

it('shows every user to the instance super-admin', function (): void {
    $setup = twoOrganisations();
    $superAdmin = grantInstanceSuperAdmin(User::factory()->create(['email' => 'root@example.com']));

    expect(listedEmails($this, $superAdmin))->toContain('bea@b.example', 'ben@b.example', 'ada@a.example');
});

it('cannot change, delete or reset the password of another organisation\'s user', function (): void {
    $setup = twoOrganisations();

    foreach ([$setup['userB'], $setup['groupMemberB']] as $target) {
        $this->actingAs($setup['adminA'])->put(route('users.update', $target), [
            'first_name' => 'Changed', 'email' => $target->email, 'roles' => [RoleEnum::Reader->value], 'is_active' => true,
        ])->assertForbidden();
        $this->actingAs($setup['adminA'])->delete(route('users.destroy', $target))->assertForbidden();
        $this->actingAs($setup['adminA'])->post(route('users.password-reset', $target))->assertForbidden();
    }

    expect($setup['userB']->fresh())->not->toBeNull();
});

it('does not add another organisation\'s user to a group', function (): void {
    $setup = twoOrganisations();

    $this->actingAs($setup['adminA'])->post(route('groups.store'), [
        'name' => 'Mixed',
        'user_ids' => [$setup['readerA']->public_id, $setup['userB']->public_id],
    ])->assertSessionHasErrors('user_ids.1');
});

it('lists the global roles and the current organisation\'s, never another organisation\'s', function (): void {
    $setup = twoOrganisations();

    $this->actingAs($setup['adminA'])->get(route('roles.index'))
        ->assertInertia(fn (Assert $page) => $page->where('roles.data', fn ($roles) => collect($roles)->pluck('name')->sort()->values()->all()
            === ['a-auditors', RoleEnum::Admin->value, RoleEnum::Reader->value, RoleEnum::SuperAdmin->value]));

    $this->actingAs($setup['adminA'])->get(route('roles.edit', $setup['roleA']))->assertOk();
    $this->actingAs($setup['adminA'])->get(route('roles.edit', $setup['roleB']))->assertForbidden();
    $this->actingAs($setup['adminA'])->put(route('roles.update', $setup['roleB']), ['name' => 'taken', 'permissions' => []])->assertForbidden();
    $this->actingAs($setup['adminA'])->delete(route('roles.destroy', $setup['roleB']))->assertForbidden();

    $assignable = $this->actingAs($setup['adminA'])->getJson(route('users.assignable-roles'))->assertOk()->json('data');
    expect(array_column($assignable, 'name'))->not->toContain('b-auditors');

    $superAdmin = grantInstanceSuperAdmin(User::factory()->create());
    $this->actingAs($superAdmin)->get(route('roles.edit', $setup['roleB']))->assertOk();
});

/**
 * A user of both organisations: a reader in A, a principal and a group seat in B.
 */
function sharedAccount(array $setup): User
{
    $shared = assignOrganisationRole(User::factory()->create(['first_name' => 'Sam', 'last_name' => 'Shared', 'email' => 'sam@shared.example']), RoleEnum::Reader->value, $setup['organisationA'], withPerimeter: false);
    Principal::factory()->create(['organisation_id' => $setup['organisationB'], 'user_id' => $shared->id]);
    writeGroupFixture($setup['groupB'], fn ($write) => $write->addMember($setup['groupB'], $shared, isProvisioning: true));
    setPermissionsTeamId($setup['organisationA']);

    return $shared->fresh();
}

/**
 * @return array<string, mixed>
 */
function unchangedAccountPayload(User $target, array $overrides = []): array
{
    return [
        'first_name' => $target->first_name,
        'last_name' => $target->last_name,
        'email' => $target->email,
        'roles' => [RoleEnum::Reader->value],
        'is_active' => $target->is_active,
        ...$overrides,
    ];
}

it('shows on Permissions only the roles the admin may see', function (): void {
    $setup = twoOrganisations();
    $setup['roleA']->givePermissionTo(PermissionEnum::CanShowUsers->value);
    $setup['roleB']->givePermissionTo(PermissionEnum::CanShowUsers->value);

    $this->actingAs($setup['adminA'])->get(route('permissions.index', ['per_page' => 100]))
        ->assertInertia(fn (Assert $page) => $page->where('permissions.data', function ($permissions) {
            $roles = collect($permissions)->firstWhere('name', PermissionEnum::CanShowUsers->value)['roles'];

            return in_array('a-auditors', $roles, true) && ! in_array('b-auditors', $roles, true);
        }));
});

it('assigns only the admin\'s own groups on the user form, and keeps a shared user\'s other seats', function (): void {
    $setup = twoOrganisations();
    $shared = sharedAccount($setup);

    // Another organisation's group is refused, on create and on update.
    $this->actingAs($setup['adminA'])->post(route('users.store'), [
        'first_name' => 'New', 'email' => 'new@a.example', 'password' => 'correct-horse-battery', 'roles' => [RoleEnum::Reader->value], 'is_active' => true,
        'group_ids' => [$setup['groupB']->public_id],
    ])->assertSessionHasErrors('group_ids.0');
    $this->actingAs($setup['adminA'])->put(route('users.update', $setup['readerA']), unchangedAccountPayload($setup['readerA'], ['group_ids' => [$setup['groupB']->public_id]]))
        ->assertSessionHasErrors('group_ids.0');

    // Replacing the shared user's groups from A changes only the A seats.
    $this->actingAs($setup['adminA'])->put(route('users.update', $shared), unchangedAccountPayload($shared, ['group_ids' => [$setup['groupA']->public_id]]))
        ->assertSessionHasNoErrors();

    expect($shared->groups()->pluck('user_groups.id')->sort()->values()->all())
        ->toBe(collect([$setup['groupA']->id, $setup['groupB']->id])->sort()->values()->all());

    // The list shows A's seats only.
    $row = collect($this->actingAs($setup['adminA'])->getJson(route('users.index', ['per_page' => 100]))->json('data'))->firstWhere('email', 'sam@shared.example');
    expect(array_column($row['groups'], 'name'))->toBe(['A team']);
});

it('leaves a shared account\'s login, profile, password and existence to the instance super-admin', function (): void {
    $setup = twoOrganisations();
    $shared = sharedAccount($setup);

    $this->actingAs($setup['adminA'])->put(route('users.update', $shared), unchangedAccountPayload($shared, ['email' => 'taken@a.example']))
        ->assertSessionHasErrors('email');
    $this->actingAs($setup['adminA'])->put(route('users.update', $shared), unchangedAccountPayload($shared, ['password' => 'another-horse-battery']))
        ->assertSessionHasErrors('email');
    $this->actingAs($setup['adminA'])->post(route('users.password-reset', $shared))->assertForbidden();
    $this->actingAs($setup['adminA'])->delete(route('users.destroy', $shared))->assertForbidden();

    // Its role in A stays the admin's to change.
    $this->actingAs($setup['adminA'])->put(route('users.update', $shared), unchangedAccountPayload($shared, ['roles' => [RoleEnum::Admin->value]]))
        ->assertSessionHasNoErrors();

    expect($shared->fresh()->email)->toBe('sam@shared.example');

    $superAdmin = grantInstanceSuperAdmin(User::factory()->create());
    $this->actingAs($superAdmin)->put(route('users.update', $shared), unchangedAccountPayload($shared, ['email' => 'sam@new.example']))
        ->assertSessionHasNoErrors();

    expect($shared->fresh()->email)->toBe('sam@new.example');
});

it('leaves global role definitions to the instance super-admin and creates an admin\'s roles in their organisation', function (): void {
    $setup = twoOrganisations();
    $global = Role::query()->create(['name' => 'shared-auditors', 'guard_name' => 'web', 'organisation_id' => null]);

    $this->actingAs($setup['adminA'])->get(route('roles.edit', $global))->assertOk();
    $this->actingAs($setup['adminA'])->put(route('roles.update', $global), ['name' => 'renamed', 'permissions' => []])->assertForbidden();
    $this->actingAs($setup['adminA'])->delete(route('roles.destroy', $global))->assertForbidden();
    $this->actingAs($setup['adminA'])->put(route('roles.update', $setup['roleA']), ['name' => 'a-auditors', 'permissions' => []])->assertRedirect();

    $this->actingAs($setup['adminA'])->post(route('roles.store'), ['name' => 'a-editors', 'permissions' => []])->assertRedirect();
    expect(Role::query()->where('name', 'a-editors')->value('organisation_id'))->toBe($setup['organisationA']);

    // Another organisation's role name neither clashes nor leaks.
    $this->actingAs($setup['adminA'])->post(route('roles.store'), ['name' => 'b-auditors', 'permissions' => []])->assertSessionHasNoErrors();

    $superAdmin = grantInstanceSuperAdmin(User::factory()->create());
    $this->actingAs($superAdmin)->put(route('roles.update', $global), ['name' => 'renamed', 'permissions' => []])->assertRedirect();
    expect($global->fresh()->name)->toBe('renamed');
});

it('neither shows nor grants another organisation\'s role attached to a group', function (): void {
    $setup = twoOrganisations();
    $setup['roleB']->givePermissionTo(PermissionEnum::CanDeleteUsers->value);
    // Simulate a pre-existing malformed pivot. Guarded writes refuse this assignment.
    DB::table('user_group_role')->insert(['user_group_id' => $setup['groupA']->id, 'role_id' => $setup['roleB']->id]);
    DB::table('user_group_user')->insert(['user_group_id' => $setup['groupA']->id, 'user_id' => $setup['readerA']->id]);

    $row = collect($this->actingAs($setup['adminA'])->getJson(route('groups.index'))->json('data'))->firstWhere('name', 'A team');
    expect(array_column($row['roles'], 'name'))->toBe([]);

    setPermissionsTeamId($setup['organisationA']);
    expect(app(EffectivePermissionResolverService::class)->permissionsFor($setup['readerA']->fresh()))
        ->not->toContain(PermissionEnum::CanDeleteUsers->value);
});

it('answers a malformed member id with a validation error', function (): void {
    $setup = twoOrganisations();

    $this->actingAs($setup['adminA'])->post(route('groups.store'), ['name' => 'Odd', 'user_ids' => ['not-a-uuid', 42]])
        ->assertSessionHasErrors(['user_ids.0', 'user_ids.1']);
});

it('keeps a shared account active when the update leaves the active state out', function (): void {
    $setup = twoOrganisations();
    $shared = sharedAccount($setup);
    $payload = unchangedAccountPayload($shared, ['roles' => [RoleEnum::Admin->value]]);
    unset($payload['is_active']);

    $this->actingAs($setup['adminA'])->put(route('users.update', $shared), $payload)->assertSessionHasNoErrors();

    expect($shared->fresh()->is_active)->toBeTrue();

    // Saying so explicitly is still an account change, left to the instance super-admin.
    $this->actingAs($setup['adminA'])->put(route('users.update', $shared), unchangedAccountPayload($shared, ['is_active' => false]))
        ->assertSessionHasErrors('email');
    expect($shared->fresh()->is_active)->toBeTrue();
});

it('keeps a shared user\'s seat in another organisation\'s trashed group, and logs only public IDs for the admin\'s seats', function (): void {
    $setup = twoOrganisations();
    $shared = sharedAccount($setup);
    writeGroupFixture($setup['groupB'], fn ($write) => $write->delete($setup['groupB'], isProvisioning: true));

    $this->actingAs($setup['adminA'])->put(route('users.update', $shared), unchangedAccountPayload($shared, ['group_ids' => [$setup['groupA']->public_id]]))
        ->assertSessionHasNoErrors();

    writeGroupFixture($setup['groupB'], fn ($write) => $write->restore($setup['groupB'], isProvisioning: true));
    expect($shared->groups()->pluck('user_groups.id')->sort()->values()->all())
        ->toBe(collect([$setup['groupA']->id, $setup['groupB']->id])->sort()->values()->all());

    $logged = Activity::query()->where('event', 'groups_synced')->where('subject_id', $shared->id)->latest('id')->value('properties');
    expect(collect($logged)->get('group_ids'))->toBe([$setup['groupA']->public_id]);
});

it('keeps one role definition per name wherever roles are assigned by name', function (): void {
    $setup = twoOrganisations();
    $superAdmin = grantInstanceSuperAdmin(User::factory()->create());

    // A global role may not take a name an organisation already uses, nor the reverse.
    $this->actingAs($superAdmin)->post(route('roles.store'), ['name' => 'a-auditors', 'permissions' => []])->assertSessionHasErrors('name');
    Role::query()->create(['name' => 'shared-auditors', 'guard_name' => 'web', 'organisation_id' => null]);
    $this->actingAs($setup['adminA'])->post(route('roles.store'), ['name' => 'shared-auditors', 'permissions' => []])->assertSessionHasErrors('name');

    // The super-admin renaming A's role is checked against A's names, not only the global ones.
    $this->actingAs($superAdmin)->put(route('roles.update', $setup['roleA']), ['name' => 'b-auditors', 'permissions' => []])->assertSessionHasNoErrors();
    expect($setup['roleA']->fresh()->name)->toBe('b-auditors');
});

it('judges a group\'s roles by definition, not by a shared name', function (): void {
    $setup = twoOrganisations();
    // Legacy data: a global and an A role with the same name, only the A one grantable.
    $global = Role::query()->create(['name' => 'auditors', 'guard_name' => 'web', 'organisation_id' => null]);
    $global->givePermissionTo(PermissionEnum::CanDeleteUsers->value);
    $local = Role::query()->create(['name' => 'auditors', 'guard_name' => 'web', 'organisation_id' => $setup['organisationA']]);
    $manager = Role::query()->create(['name' => 'group-manager', 'guard_name' => 'web', 'organisation_id' => null]);
    $manager->givePermissionTo([PermissionEnum::CanShowGroups->value, PermissionEnum::CanCreateGroups->value]);
    $groupManager = assignOrganisationRole(User::factory()->create(), $manager, $setup['organisationA']);

    $this->actingAs($groupManager)->post(route('groups.store'), ['name' => 'With global', 'role_ids' => [$global->id]])
        ->assertSessionHasErrors('role_ids.0');
    $this->actingAs($groupManager)->post(route('groups.store'), ['name' => 'With local', 'role_ids' => [$local->id]])
        ->assertSessionHasNoErrors();
});

it('leaves the permissions sync to the instance super-admin', function (): void {
    $setup = twoOrganisations();
    Role::findByName(RoleEnum::Admin->value)->givePermissionTo(PermissionEnum::CanEditPermissions->value);

    $this->actingAs($setup['adminA'])->post(route('permissions.sync'))->assertForbidden();

    $superAdmin = grantInstanceSuperAdmin(User::factory()->create());
    $this->actingAs($superAdmin)->post(route('permissions.sync'))->assertRedirect();
});
