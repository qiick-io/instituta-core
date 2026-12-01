<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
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
 * @return array{organisationA: string, organisationB: string, adminA: User, readerA: User, inactiveA: User, groupMemberA: User, userB: User, groupMemberB: User, roleA: Role, roleB: Role}
 */
function twoOrganisations(): array
{
    $organisationB = Organisation::factory()->create()->id;
    $userB = User::factory()->create(['first_name' => 'Bea', 'last_name' => 'Other', 'email' => 'bea@b.example']);
    Principal::factory()->create(['organisation_id' => $organisationB, 'user_id' => $userB->id]);
    $groupMemberB = User::factory()->create(['first_name' => 'Ben', 'last_name' => 'Grouped', 'email' => 'ben@b.example']);
    UserGroup::factory()->create(['organisation_id' => $organisationB])->users()->attach($groupMemberB->id);
    $roleB = Role::query()->create(['name' => 'b-auditors', 'guard_name' => 'web', 'organisation_id' => $organisationB]);

    // Organisation A last, so it is the permissions team the requests start from.
    $organisationA = Organisation::factory()->create()->id;
    $adminA = assignOrganisationRole(User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'ada@a.example']), RoleEnum::Admin->value, $organisationA);
    $readerA = assignOrganisationRole(User::factory()->create(['first_name' => 'Rita', 'last_name' => 'Reader', 'email' => 'rita@a.example']), RoleEnum::Reader->value, $organisationA);
    $inactiveA = assignOrganisationRole(User::factory()->create(['first_name' => 'Ivo', 'last_name' => 'Inactive', 'email' => 'ivo@a.example', 'is_active' => false]), RoleEnum::Reader->value, $organisationA);
    $groupMemberA = User::factory()->create(['first_name' => 'Gia', 'last_name' => 'Grouped', 'email' => 'gia@a.example']);
    UserGroup::factory()->create(['organisation_id' => $organisationA])->users()->attach($groupMemberA->id);
    $roleA = Role::query()->create(['name' => 'a-auditors', 'guard_name' => 'web', 'organisation_id' => $organisationA]);

    return compact('organisationA', 'organisationB', 'adminA', 'readerA', 'inactiveA', 'groupMemberA', 'userB', 'groupMemberB', 'roleA', 'roleB');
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

    foreach ([$setup['adminA'], $setup['readerA']] as $actor) {
        expect(listedEmails($this, $actor))->toBe(['ada@a.example', 'gia@a.example', 'ivo@a.example', 'rita@a.example']);
    }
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

    $this->actingAs($setup['readerA'])->get(route('roles.index'))
        ->assertInertia(fn (Assert $page) => $page->where('roles.data', fn ($roles) => collect($roles)->pluck('name')->sort()->values()->all()
            === ['a-auditors', RoleEnum::Admin->value, RoleEnum::Reader->value, RoleEnum::SuperAdmin->value]));

    $this->actingAs($setup['readerA'])->get(route('roles.edit', $setup['roleA']))->assertOk();
    $this->actingAs($setup['readerA'])->get(route('roles.edit', $setup['roleB']))->assertForbidden();
    $this->actingAs($setup['adminA'])->put(route('roles.update', $setup['roleB']), ['name' => 'taken', 'permissions' => []])->assertForbidden();
    $this->actingAs($setup['adminA'])->delete(route('roles.destroy', $setup['roleB']))->assertForbidden();

    $assignable = $this->actingAs($setup['adminA'])->getJson(route('users.assignable-roles'))->assertOk()->json('data');
    expect(array_column($assignable, 'name'))->not->toContain('b-auditors');

    $superAdmin = grantInstanceSuperAdmin(User::factory()->create());
    $this->actingAs($superAdmin)->get(route('roles.edit', $setup['roleB']))->assertOk();
});
