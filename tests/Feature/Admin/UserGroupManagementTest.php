<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\RoleGrantService;
use App\Services\StepUp\StepUpActionService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Access\Testing\PerimeterConformanceService;

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

/**
 * A user whose only access is a custom role with the given permissions, in a known organisation.
 *
 * @param  list<PermissionEnum>  $permissions
 * @return array{0: User, 1: string}
 */
function groupManager(array $permissions): array
{
    $organisation = Organisation::factory()->create();
    $role = Role::query()->firstOrCreate(['name' => 'groups-manager', 'guard_name' => 'web', 'organisation_id' => null]);
    $role->syncPermissions(array_map(fn (PermissionEnum $permission): string => $permission->value, $permissions));

    return [
        assignOrganisationRole(User::factory()->create(), $role, $organisation->id),
        $organisation->id,
    ];
}

/**
 * @return list<PermissionEnum>
 */
function allGroupPermissions(): array
{
    return [
        PermissionEnum::CanShowGroups,
        PermissionEnum::CanCreateGroups,
        PermissionEnum::CanEditGroups,
        PermissionEnum::CanDeleteGroups,
        PermissionEnum::CanRestoreGroups,
        PermissionEnum::CanForceDeleteGroups,
    ];
}

it('sends guests to the login page', function (): void {
    $this->get(route('groups.index'))->assertRedirect(route('login'));
});

it('reserves an active group name only in its own organisation', function (): void {
    [$manager, $organisationId] = groupManager(allGroupPermissions());
    app(PerimeterConformanceService::class)->assertGuardedUserGroupRelation($manager->groups());
    UserGroup::factory()->create(['name' => 'Operations']);

    $this->actingAs($manager)->post(route('groups.store'), ['name' => 'Operations'])
        ->assertRedirect(route('groups.index'))
        ->assertSessionHasNoErrors();

    $this->post(route('groups.store'), ['name' => 'Operations'])->assertSessionHasErrors('name');

    expect(UserGroup::query()->forOrganisation($organisationId)->where('name', 'Operations')->sole()->public_id)
        ->toBeUuid();
});

it('forbids users without group permissions', function (): void {
    $user = User::factory()->create();
    $group = UserGroup::factory()->create();

    $this->actingAs($user)->get(route('groups.index'))->assertForbidden();
    $this->actingAs($user)->post(route('groups.store'), ['name' => 'Nope'])->assertForbidden();
    $this->actingAs($user)->put(route('groups.update', $group), ['name' => 'Nope'])->assertForbidden();
    $this->actingAs($user)->delete(route('groups.destroy', $group))->assertForbidden();
    $this->actingAs($user)->post(route('groups.bulk-actions'), ['action' => 'delete', 'ids' => [$group->public_id]])->assertForbidden();
});

it('lists groups with search, members and the trash filter', function (): void {
    [$manager, $organisationId] = groupManager([PermissionEnum::CanShowGroups]);
    $member = User::factory()->create();
    $editors = UserGroup::factory()->create(['name' => 'Editors', 'organisation_id' => $organisationId]);
    writeGroupFixture($editors, fn ($write) => $write->addMember($editors, $member, isProvisioning: true));
    UserGroup::factory()->create(['name' => 'Support team', 'organisation_id' => $organisationId]);

    $this->actingAs($manager)
        ->get(route('groups.index', ['search' => 'editor']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/groups/index')
            ->has('groups.data', 1)
            ->where('groups.data.0.name', 'Editors')
            ->where('groups.data.0.user_ids', [$member->public_id])
            ->has('groups.data.0.users', 1)
            ->where('filters.search', 'editor')
            ->where('filters.trashed', false));
});

it('lists each grantable role ID when two group role definitions share a name', function (): void {
    [$manager, $organisationId] = groupManager([PermissionEnum::CanShowGroups]);
    $globalRole = Role::query()->create(['name' => 'group-viewer', 'guard_name' => 'web', 'organisation_id' => null]);
    $organisationRole = Role::query()->create(['name' => 'group-viewer', 'guard_name' => 'web', 'organisation_id' => $organisationId]);
    $globalRole->givePermissionTo(PermissionEnum::CanShowGroups->value);
    $organisationRole->givePermissionTo(PermissionEnum::CanShowGroups->value);

    $this->actingAs($manager)->get(route('groups.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('roles', fn ($roles): bool => $roles
            ->where('name', 'group-viewer')->pluck('id')->sort()->values()->all() === [$globalRole->id, $organisationRole->id]));
});

it('sorts groups by name and update time', function (): void {
    [$manager, $organisationId] = groupManager([PermissionEnum::CanShowGroups]);
    $zebra = UserGroup::factory()->create(['name' => 'Zebra', 'organisation_id' => $organisationId, 'updated_at' => now()->subDay()]);
    $alpha = UserGroup::factory()->create(['name' => 'Alpha', 'organisation_id' => $organisationId, 'updated_at' => now()]);

    $this->actingAs($manager)->get(route('groups.index', ['sort' => 'name', 'direction' => 'asc']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('groups.data.0.id', $alpha->public_id)
            ->where('groups.data.1.id', $zebra->public_id)
            ->where('filters.sort', 'name')
            ->where('filters.direction', 'asc'));

    $this->actingAs($manager)->get(route('groups.index', ['sort' => 'updated_at', 'direction' => 'desc']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('groups.data.0.id', $alpha->public_id)
            ->where('filters.sort', 'updated_at'));
});

it('returns public group IDs and Spatie role keys in the group picker JSON', function (): void {
    [$manager, $organisationId] = groupManager([PermissionEnum::CanShowGroups]);
    $group = UserGroup::factory()->create(['name' => 'Picker Group', 'organisation_id' => $organisationId]);
    $role = Role::findByName(RoleEnum::Reader->value);
    writeGroupFixture($group, fn ($write) => $write->syncRoles($group, [$role->id], isProvisioning: true));

    $this->actingAs($manager)
        ->getJson(route('groups.index', ['search' => 'Picker Group']))
        ->assertOk()
        ->assertJsonPath('data.0.id', $group->public_id)
        ->assertJsonPath('data.0.public_id', $group->public_id)
        ->assertJsonPath('data.0.role_ids', [$role->id])
        ->assertJsonPath('data.0.roles.0.id', $role->id)
        ->assertJsonPath('data.0.name', 'Picker Group')
        ->assertJsonStructure(['data', 'links', 'meta']);
});

it('creates, updates and soft deletes a group with members and roles', function (): void {
    $reader = Role::findByName(RoleEnum::Reader->value);
    $organisation = Organisation::factory()->create();
    // A member of the organisation: a group only takes users its admin may see (#434).
    $member = assignOrganisationRole(User::factory()->create(), RoleEnum::Reader->value, $organisation->id);
    $this->actingAs(assignOrganisationRole(User::factory()->create(), RoleEnum::Admin->value, $organisation->id));

    $this->post(route('groups.store'), [
        'name' => 'Content',
        'description' => 'Content editors',
        'user_ids' => [$member->public_id],
        'role_ids' => [$reader->id],
    ])->assertRedirect(route('groups.index'));

    $group = UserGroup::query()->where('name', 'Content')->sole();

    expect($group->organisation_id)->toBe($organisation->id)
        ->and($group->is_instance)->toBeFalse()
        ->and($group->users()->pluck('users.id')->all())->toBe([$member->id])
        ->and($group->roles()->pluck('roles.id')->all())->toBe([$reader->id]);

    $this->put(route('groups.update', $group), [
        'name' => 'Content updated',
        'description' => 'Updated',
        'user_ids' => [],
        'role_ids' => [$reader->id],
    ])->assertRedirect(route('groups.index'));

    $group->refresh();

    expect($group->name)->toBe('Content updated')
        ->and($group->users()->count())->toBe(0);

    $this->delete(route('groups.destroy', $group))->assertRedirect(route('groups.index'));

    expect($group->fresh()?->trashed())->toBeTrue();
});

it('keeps members and roles when the update omits them', function (): void {
    $organisation = Organisation::factory()->create();
    $member = User::factory()->create();
    $reader = Role::findByName(RoleEnum::Reader->value);
    $group = UserGroup::factory()->create([
        'name' => 'Stable',
        'description' => 'Before',
        'organisation_id' => $organisation->id,
    ]);
    writeGroupFixture($group, fn ($write) => $write->addMember($group, $member, isProvisioning: true));
    writeGroupFixture($group, fn ($write) => $write->syncRoles($group, [$reader->id], isProvisioning: true));

    $this->actingAs(assignOrganisationRole(User::factory()->create(), RoleEnum::Admin->value, $organisation->id))
        ->put(route('groups.update', $group), ['name' => 'Stable', 'description' => 'After'])
        ->assertRedirect(route('groups.index'));

    expect($group->fresh()?->description)->toBe('After')
        ->and($group->users()->pluck('users.id')->all())->toBe([$member->id])
        ->and($group->roles()->pluck('roles.id')->all())->toBe([$reader->id]);
});

it('soft deletes, restores, force deletes and bulk manages groups', function (): void {
    [$manager, $organisationId] = groupManager(allGroupPermissions());
    $this->actingAs($manager);
    $victim = UserGroup::factory()->create(['name' => 'Victim', 'organisation_id' => $organisationId]);
    $bulkGroups = UserGroup::factory()->count(2)->create(['organisation_id' => $organisationId]);
    $bulkIds = $bulkGroups->pluck('public_id')->all();

    $this->delete(route('groups.destroy', $victim))->assertRedirect(route('groups.index'));
    expect($victim->fresh()?->trashed())->toBeTrue();

    $this->get(route('groups.index', ['trashed' => 1]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.trashed', true)
            ->has('groups.data', 1)
            ->where('groups.data.0.name', 'Victim'));

    $this->post(route('groups.restore', $victim))->assertRedirect(route('groups.index', ['trashed' => 1]));
    expect($victim->fresh()?->trashed())->toBeFalse();

    writeGroupFixture($victim, fn ($write) => $write->delete($victim, isProvisioning: true));
    $this->delete(route('groups.force-delete', $victim))->assertRedirect(route('groups.index', ['trashed' => 1]));
    expect(UserGroup::withTrashed()->find($victim->id))->toBeNull();

    $this->post(route('groups.bulk-actions'), ['action' => 'delete', 'ids' => $bulkIds])->assertRedirect();
    expect(UserGroup::query()->whereIn('public_id', $bulkIds)->count())->toBe(0);

    $this->post(route('groups.bulk-actions'), ['action' => 'restore', 'ids' => $bulkIds])->assertRedirect();
    expect(UserGroup::query()->whereIn('public_id', $bulkIds)->count())->toBe(2);

    // force_delete only applies to trashed groups.
    $this->post(route('groups.bulk-actions'), ['action' => 'force_delete', 'ids' => $bulkIds])->assertRedirect();
    expect(UserGroup::query()->whereIn('public_id', $bulkIds)->count())->toBe(2);

    foreach (UserGroup::query()->whereIn('public_id', $bulkIds)->get() as $group) {
        writeGroupFixture($group, fn ($write) => $write->delete($group, isProvisioning: true));
    }
    $this->post(route('groups.bulk-actions'), ['action' => 'force_delete', 'ids' => $bulkIds])->assertRedirect();
    expect(UserGroup::withTrashed()->whereIn('public_id', $bulkIds)->count())->toBe(0);
});

it('rejects roles the group manager could not grant', function (): void {
    $member = User::factory()->create();
    [$manager, $organisationId] = groupManager(allGroupPermissions());
    $superAdminGroup = UserGroup::factory()->create(['organisation_id' => $organisationId]);
    writeGroupFixture($superAdminGroup, fn ($write) => $write->syncRoles($superAdminGroup, [Role::findByName(RoleEnum::SuperAdmin->value)->id], isProvisioning: true));

    $this->actingAs($manager)
        ->post(route('groups.store'), [
            'name' => 'Escalation',
            'user_ids' => [$manager->public_id, $member->public_id],
            'role_ids' => [Role::findByName(RoleEnum::Admin->value)->id],
        ])
        ->assertSessionHasErrors('role_ids.0');

    expect(UserGroup::query()->where('name', 'Escalation')->exists())->toBeFalse();

    $this->actingAs($manager)
        ->put(route('groups.update', $superAdminGroup), ['name' => 'Mine now', 'user_ids' => [$manager->public_id]])
        ->assertForbidden();

    $this->actingAs($manager)
        ->post(route('groups.bulk-actions'), ['action' => 'delete', 'ids' => [$superAdminGroup->public_id]])
        ->assertSessionHasErrors(['ids' => 'You cannot change groups that carry roles you cannot grant.']);

    expect($superAdminGroup->fresh()?->trashed())->toBeFalse();
});

it('accepts only public UUIDs in bulk group actions, and checks and changes the same groups', function (string $action, mixed $id, string $errorField): void {
    [$manager, $organisationId] = groupManager(allGroupPermissions());
    // ID 1 is what a lenient cast makes of true or a nested array.
    $group = UserGroup::factory()->create(['id' => 1, 'organisation_id' => $organisationId]);
    writeGroupFixture($group, fn ($write) => $write->syncRoles($group, [Role::findByName(RoleEnum::SuperAdmin->value)->id], isProvisioning: true));

    if ($action !== 'delete') {
        writeGroupFixture($group, fn ($write) => $write->delete($group, isProvisioning: true));
    }

    $this->actingAs($manager)
        ->postJson(route('groups.bulk-actions'), ['action' => $action, 'ids' => [$id]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($errorField);

    expect($group->fresh()?->trashed())->toBe($action !== 'delete');
})->with(['delete', 'restore', 'force_delete'])->with([
    'integer' => [1, 'ids.0'],
    'digits' => ['1', 'ids.0'],
    'true' => [true, 'ids.0'],
    'false' => [false, 'ids.0'],
    'float' => [1.5, 'ids.0'],
    'decimal string' => ['1.0', 'ids.0'],
    'nested array' => [[1], 'ids.0'],
    'null' => [null, 'ids.0'],
    'empty string' => ['', 'ids.0'],
]);

it('refuses a whole bulk group action when one ID is not a public UUID', function (): void {
    [$manager, $organisationId] = groupManager(allGroupPermissions());
    $group = UserGroup::factory()->create(['organisation_id' => $organisationId]);

    $this->actingAs($manager)
        ->postJson(route('groups.bulk-actions'), ['action' => 'delete', 'ids' => [$group->public_id, true]])
        ->assertJsonValidationErrors('ids.1');
    expect($group->fresh()?->trashed())->toBeFalse();

    $this->postJson(route('groups.bulk-actions'), ['action' => 'delete', 'ids' => [$group->public_id]])->assertRedirect();
    expect($group->fresh()?->trashed())->toBeTrue();
});

it('validates a malformed bulk group action before asking for identity confirmation', function (): void {
    [$manager, $organisationId] = groupManager(allGroupPermissions());
    $group = UserGroup::factory()->create(['organisation_id' => $organisationId]);
    $this->actingAs($manager)->withoutAutomaticIdentityConfirmation();

    $this->postJson(route('groups.bulk-actions'), ['action' => 'delete', 'ids' => [$group->id, '3abc', true]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('ids.0');
    expect($group->fresh()?->trashed())->toBeFalse();
});

it('refuses a whole bulk group action that names a group of another organisation', function (string $action, bool $isSuperAdmin): void {
    [$manager, $organisationId] = groupManager(allGroupPermissions());
    if ($isSuperAdmin) {
        // Super-admin stands alone, so the seat in the organisation carries no role.
        $manager = grantInstanceSuperAdmin(User::factory()->create());
        createBrainGrant(['principal_id' => Principal::factory()->create(['organisation_id' => $organisationId, 'user_id' => $manager->id])->id], isOwner: true);
    }
    $local = UserGroup::factory()->create(['organisation_id' => $organisationId]);
    $foreign = UserGroup::factory()->create(['organisation_id' => Organisation::factory()->create()->id]);

    if ($action !== 'delete') {
        foreach ([$local, $foreign] as $group) {
            writeGroupFixture($group, fn ($write) => $write->delete($group, isProvisioning: true));
        }
    }

    $this->actingAs($manager);
    $bulk = fn (array $ids) => $this->postJson(route('groups.bulk-actions'), ['action' => $action, 'ids' => $ids]);

    $bulk([$foreign->public_id])->assertUnprocessable()->assertJsonValidationErrors('ids.0');
    $bulk([$local->public_id, $foreign->public_id])->assertUnprocessable()->assertJsonValidationErrors('ids.1')->assertJsonMissingValidationErrors('ids.0');

    foreach ([$local, $foreign] as $group) {
        expect(UserGroup::withTrashed()->find($group->id)?->trashed())->toBe($action !== 'delete');
    }

    $bulk([$local->public_id])->assertRedirect();
    expect(UserGroup::withTrashed()->find($local->id)?->trashed())->toBe(['delete' => true, 'restore' => false, 'force_delete' => null][$action]);
})->with(['delete', 'restore', 'force_delete'])->with(['group manager' => [false], 'instance super-admin' => [true]]);

it('refuses non-integer group and role IDs in the user and group forms', function (mixed $id): void {
    $organisation = Organisation::factory()->create();
    $this->actingAs(assignOrganisationRole(User::factory()->create(), RoleEnum::Admin->value, $organisation->id));
    $target = assignOrganisationRole(User::factory()->create(), RoleEnum::Reader->value, $organisation->id);

    $this->putJson(route('users.update', $target), ['group_ids' => [$id]])->assertJsonValidationErrors('group_ids.0');
    $this->postJson(route('groups.store'), ['name' => 'Content', 'role_ids' => [$id]])->assertJsonValidationErrors('role_ids.0');
    expect(app(RoleGrantService::class)->canGrantGroups(User::factory()->create(), [$id]))->toBeFalse();
})->with(['true' => [true], 'decimal string' => ['1.0'], 'nested array' => [[1]], 'null' => [null]]);

it('refuses a bulk proof once a named group grants other roles', function (): void {
    $organisation = Organisation::factory()->create();
    $this->actingAs(assignOrganisationRole(User::factory()->create(), RoleEnum::Admin, $organisation->id));
    $group = UserGroup::factory()->create(['organisation_id' => $organisation->id]);
    $this->withoutAutomaticIdentityConfirmation();
    $request = fn (array $headers = []) => $this->postJson(route('groups.bulk-actions'), ['action' => 'delete', 'ids' => [$group->public_id]], $headers);
    $proof = [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($request()->assertStatus(423)->json('context'))['proof']];

    DB::table('user_group_role')->insert(['user_group_id' => $group->id, 'role_id' => Role::findByName(RoleEnum::Reader->value)->id, 'created_at' => now(), 'updated_at' => now()]);

    $request($proof)->assertStatus(423);
    expect($group->fresh()?->trashed())->toBeFalse();
});

it('assigns user groups by public ID from the user form', function (): void {
    $organisation = Organisation::factory()->create();
    $group = UserGroup::factory()->create(['organisation_id' => $organisation->id]);
    writeGroupFixture($group, fn ($write) => $write->syncRoles($group, [Role::findByName(RoleEnum::Reader->value)->id], isProvisioning: true));
    $user = assignOrganisationRole(User::factory()->create(), RoleEnum::Reader->value, $organisation->id);

    $this->actingAs(assignOrganisationRole(User::factory()->create(), RoleEnum::Admin->value, $organisation->id));
    $payload = [
        'first_name' => 'Grace',
        'email' => 'grace@example.com',
        'roles' => [RoleEnum::Reader->value],
        'is_active' => true,
    ];

    $this->putJson(route('users.update', $user), [...$payload, 'group_ids' => [$group->id]])
        ->assertJsonValidationErrors('group_ids.0');

    $this->put(route('users.update', $user), [...$payload, 'group_ids' => [$group->public_id]])
        ->assertRedirect(route('users.index'));

    expect($user->groups()->pluck('user_groups.id')->all())->toBe([$group->id]);

    $this->get(route('users.index', ['search' => 'grace@example.com']))
        ->assertInertia(fn (Assert $page) => $page->where('users.data.0.groups.0.id', $group->public_id));
});

it('keeps the user form from joining groups with roles the actor cannot grant', function (): void {
    $organisation = Organisation::factory()->create();
    $superAdminGroup = UserGroup::factory()->create(['organisation_id' => $organisation->id]);
    writeGroupFixture($superAdminGroup, fn ($write) => $write->syncRoles($superAdminGroup, [Role::findByName(RoleEnum::SuperAdmin->value)->id], isProvisioning: true));
    $user = assignOrganisationRole(User::factory()->create(), RoleEnum::Reader->value, $organisation->id);

    $this->actingAs(assignOrganisationRole(User::factory()->create(), RoleEnum::Admin->value, $organisation->id))
        ->put(route('users.update', $user), [
            'first_name' => 'Grace',
            'email' => 'grace@example.com',
            'roles' => [RoleEnum::Reader->value],
            'is_active' => true,
            'group_ids' => [$superAdminGroup->public_id],
        ])
        ->assertSessionHasErrors('group_ids');

    expect($user->groups()->count())->toBe(0);
});

it('protects the last super-admin when it holds the role through a group', function (): void {
    $owner = grantInstanceSuperAdmin(User::factory()->create());
    $owners = UserGroup::query()->where('is_instance', true)->sole();

    $this->actingAs($owner)
        ->put(route('groups.update', $owners), ['name' => $owners->name, 'user_ids' => []])
        ->assertSessionHasErrors('user_ids');

    $this->actingAs($owner)
        ->delete(route('groups.destroy', $owners))
        ->assertSessionHasErrors('ids');

    $this->actingAs($owner)
        ->post(route('groups.bulk-actions'), ['action' => 'delete', 'ids' => [$owners->public_id]])
        ->assertSessionHasErrors(['ids' => 'The instance super-admin group cannot be deleted or restored.']);

    expect($owners->users()->pluck('users.id')->all())->toBe([$owner->id])
        ->and($owners->fresh()?->trashed())->toBeFalse();
});

it('refuses a proof for a group once the group grants something else', function (string $action): void {
    $organisation = Organisation::factory()->create();
    $admin = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin, $organisation->id);
    $target = assignOrganisationRole(User::factory()->create(), RoleEnum::Reader, $organisation->id);
    $reader = Role::query()->where('name', RoleEnum::Reader->value)->whereNull('organisation_id')->firstOrFail();
    $this->actingAs($admin)->post(route('groups.store'), ['name' => 'Content', 'role_ids' => []])->assertRedirect();
    $group = UserGroup::query()->where('name', 'Content')->sole();
    if ($action === 'restore') {
        $this->delete(route('groups.destroy', $group))->assertRedirect();
    }
    $this->withoutAutomaticIdentityConfirmation();
    $request = fn (array $headers = []) => $action === 'restore'
        ? $this->postJson(route('groups.restore', $group), [], $headers)
        : $this->putJson(route('users.update', $target), ['group_ids' => [$group->public_id]], $headers);

    $proof = [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($request()->assertStatus(423)->json('context'))['proof']];

    // Someone gives the group a role after the person confirmed what membership of it means.
    DB::table('user_group_role')->insert(['user_group_id' => $group->id, 'role_id' => $reader->id, 'created_at' => now(), 'updated_at' => now()]);

    $request($proof)->assertStatus(423);
    expect($action === 'restore' ? $group->fresh()->trashed() : $target->groups()->doesntExist())->toBeTrue();
})->with(['restore', 'membership']);

it('refuses a proof once the seats it would remove or the memberships it would restore have changed', function (string $case): void {
    $organisation = Organisation::factory()->create();
    $admin = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin, $organisation->id);
    $target = assignOrganisationRole(User::factory()->create(), RoleEnum::Reader, $organisation->id);
    $this->actingAs($admin);
    foreach (['Content', 'Later'] as $name) {
        $this->post(route('groups.store'), ['name' => $name, 'user_ids' => $name === 'Content' ? [$target->public_id] : []])->assertRedirect();
    }
    [$content, $later] = [UserGroup::query()->where('name', 'Content')->sole(), UserGroup::query()->where('name', 'Later')->sole()];

    if ($case === 'restored membership') {
        $this->delete(route('groups.destroy', $content))->assertRedirect();
    }
    $this->withoutAutomaticIdentityConfirmation();
    // An empty replacement removes every seat the person holds when the proof is used.
    $request = fn (array $headers = []) => $case === 'restored membership'
        ? $this->postJson(route('groups.restore', $content), [], $headers)
        : $this->putJson(route('users.update', $target), ['group_ids' => []], $headers);
    $proof = [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($request()->assertStatus(423)->json('context'))['proof']];

    if ($case === 'restored membership') {
        // Restoring gives access to the members whose seat is in force: its expiry is part of what was confirmed.
        DB::table('user_group_user')->where('user_group_id', $content->id)->update(['expires_at' => now()->addYear()]);
    } else {
        DB::table('user_group_user')->insert(['user_group_id' => $later->id, 'user_id' => $target->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    $request($proof)->assertStatus(423);
    expect($case === 'restored membership' ? $content->fresh()->trashed() : $target->groups()->count() === 2)->toBeTrue();
})->with(['seat added since', 'restored membership']);

it('binds submitted group UUIDs after the writers’ lock', function (): void {
    $organisation = Organisation::factory()->create();
    $admin = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin, $organisation->id);
    $target = assignOrganisationRole(User::factory()->create(), RoleEnum::Reader, $organisation->id);
    $groupPublicId = Str::uuid7()->toString();
    $this->actingAs($admin);
    $this->withoutAutomaticIdentityConfirmation();
    $request = fn (array $headers = []) => $this->putJson(route('users.update', $target), [
        'first_name' => $target->first_name,
        'last_name' => $target->last_name,
        'email' => $target->email,
        'roles' => [RoleEnum::Reader->value],
        'group_ids' => [$groupPublicId],
    ], $headers);
    $context = $request()->assertStatus(423)->json('context');
    $proof = [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($context)['proof']];

    // Simulate a group committed while confirmation waits for the writers' lock.
    $isGroupCreated = false;
    DB::listen(function (QueryExecuted $query) use (&$isGroupCreated, $groupPublicId, $organisation): void {
        if (! $isGroupCreated && str_contains($query->sql, 'access_locks')) {
            $isGroupCreated = true;
            UserGroup::factory()->create(['public_id' => $groupPublicId, 'organisation_id' => $organisation->id]);
        }
    });

    $request($proof)->assertStatus(423);
    expect($isGroupCreated)->toBeTrue()->and($target->groups()->exists())->toBeFalse();
});

it('removes only the seats it confirmed when a seat is added while the proof is being used', function (): void {
    $organisation = Organisation::factory()->create();
    $admin = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin, $organisation->id);
    $target = assignOrganisationRole(User::factory()->create(), RoleEnum::Reader, $organisation->id);
    $this->actingAs($admin);
    foreach (['Content', 'Later'] as $name) {
        $this->post(route('groups.store'), ['name' => $name, 'user_ids' => $name === 'Content' ? [$target->public_id] : []])->assertRedirect();
    }
    $later = UserGroup::query()->where('name', 'Later')->sole();
    $this->withoutAutomaticIdentityConfirmation();
    $context = $this->putJson(route('users.update', $target), ['group_ids' => []])->assertStatus(423)->json('context');
    $proof = [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($context)['proof']];

    // Another administrator seats the person in a second group just before this request gets the
    // lock that every membership writer takes. The seats are read after it, so the proof no longer fits.
    $isSeated = false;
    DB::listen(function (QueryExecuted $query) use (&$isSeated, $later, $target): void {
        if (! $isSeated && str_contains($query->sql, 'access_locks')) {
            $isSeated = true;
            DB::table('user_group_user')->insert(['user_group_id' => $later->id, 'user_id' => $target->id, 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    $this->putJson(route('users.update', $target), ['group_ids' => []], $proof)->assertStatus(423);
    expect($isSeated)->toBeTrue()->and($target->groups()->count())->toBe(2);
});

it('takes the writers’ lock before any role row, also when a confirmation or a role change names only roles', function (string $path): void {
    $role = Role::query()->where('name', RoleEnum::Reader->value)->firstOrFail();
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    match ($path) {
        'confirmation' => app(StepUpActionService::class)->accessBinding([], roleNames: [RoleEnum::Reader->value]),
        'role change' => Role::lockDefinitions([$role->name], $role->id),
    };

    $writers = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'access_locks'));
    $roles = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "roles"'));
    expect($writers)->toBeInt()->and($roles)->toBeInt()->and($writers)->toBeLessThan($roles);
})->with(['confirmation', 'role change']);
