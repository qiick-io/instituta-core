<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\BrainGrantData;
use App\Enums\CompanyKindEnum;
use App\Enums\RoleEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\BrainGrantService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Qiick\Access\Enums\GrantSubjectEnum;

/**
 * A group gives its members brain access (#258): grants follow membership and the group's
 * access, the widest role wins and the area limits add up across groups (#334), and a person's own
 * grant is never touched: the group grant sits next to it.
 */
beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->organisation = Organisation::factory()->create(['name' => 'Qiick']);
    $this->client = Company::factory()->create(['organisation_id' => $this->organisation->id, 'kind' => CompanyKindEnum::Client, 'name' => 'Acme']);
    $this->admin = grantInstanceSuperAdmin(User::factory()->create());
    app(GrantOrganisationAccessAction::class)->execute($this->admin, $this->organisation, BrainRoleEnum::Owner);
});

/**
 * The group grant of a user on a scope, or null.
 */
function groupGrantOf(User $user, string $scopeId): ?BrainGrantData
{
    return $user->principals()->get()->flatMap(fn ($principal) => brainGrantsFor($principal))
        ->filter(fn (BrainGrantData $grant): bool => $grant->scopeId === $scopeId && $grant->subjectKind === GrantSubjectEnum::Group)
        ->sortBy(fn (BrainGrantData $grant) => array_search($grant->role, BrainRoleEnum::cases(), true))->first();
}

/**
 * The grant a user holds on their own on a scope, or null.
 */
function ownGrantOf(User $user, string $scopeId): ?BrainGrantData
{
    return $user->principals()->get()->flatMap(fn ($principal) => brainGrantsFor($principal))
        ->first(fn (BrainGrantData $grant): bool => $grant->scopeId === $scopeId && $grant->subjectKind === GrantSubjectEnum::Principal);
}

it('gives every member the group brain access and takes it back', function (): void {
    [$alice, $bruno] = User::factory()->count(2)->create()->all();

    $this->actingAs($this->admin)->post(route('groups.store'), [
        'name' => 'Acme team',
        'user_ids' => [$alice->public_id, $bruno->public_id],
        'brain_scope' => 'company:'.$this->client->id,
        'brain_role' => 'member',
    ])->assertRedirect();

    $group = UserGroup::query()->where('name', 'Acme team')->sole();
    $grant = groupGrantOf($alice, $this->client->id);

    expect($grant?->role)->toBe(BrainRoleEnum::Member)
        ->and($grant?->subjectId)->toBe($group->id)
        ->and(groupGrantOf($bruno, $this->client->id))->not->toBeNull();

    // Bruno leaves: only his grant goes.
    $this->actingAs($this->admin)->put(route('groups.update', $group), [
        'name' => 'Acme team',
        'user_ids' => [$alice->public_id],
    ])->assertRedirect();

    expect(groupGrantOf($bruno, $this->client->id))->toBeNull()
        ->and(groupGrantOf($alice, $this->client->id))->not->toBeNull();

    // The access is withdrawn: Alice's grant goes too.
    $this->actingAs($this->admin)->put(route('groups.update', $group), [
        'name' => 'Acme team',
        'brain_scope' => '',
    ])->assertRedirect();

    expect(groupGrantOf($alice, $this->client->id))->toBeNull();
});

it('keeps a person\'s own grant and gives the widest role across groups', function (): void {
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $this->organisation, BrainRoleEnum::Owner);
    $carla = User::factory()->create();

    foreach (['Guests' => 'guest', 'Members' => 'member'] as $name => $role) {
        $this->actingAs($this->admin)->post(route('groups.store'), [
            'name' => $name,
            'user_ids' => [$owner->public_id, $carla->public_id],
            'brain_scope' => 'organisation:'.$this->organisation->id,
            'brain_role' => $role,
        ])->assertRedirect();
    }

    expect(ownGrantOf($owner, $this->organisation->id)?->role)->toBe(BrainRoleEnum::Owner)
        ->and(groupGrantOf($owner, $this->organisation->id)?->role)->toBe(BrainRoleEnum::Member)
        ->and(groupGrantOf($carla, $this->organisation->id)?->role)->toBe(BrainRoleEnum::Member);
});

it('keeps the complete predicates separate across groups', function (): void {
    $erin = User::factory()->create();
    $limits = [
        'Developers' => ['brain_areas' => ['rules', 'decisions'], 'brain_path_prefix' => 'rules/engineering', 'brain_max_visibility' => 'public'],
        'Writers' => ['brain_areas' => ['style'], 'brain_path_prefix' => '', 'brain_max_visibility' => ''],
    ];

    foreach ($limits as $name => $limit) {
        $this->actingAs($this->admin)->post(route('groups.store'), [
            'name' => $name,
            'user_ids' => [$erin->public_id],
            'brain_scope' => 'organisation:'.$this->organisation->id,
            'brain_role' => 'member',
            ...$limit,
        ])->assertSessionHasNoErrors();
    }

    $access = app(BrainGrantService::class)->forGroup(UserGroup::query()->where('name', 'Developers')->sole())->sole();
    expect($access->areas)->toBe(['rules', 'decisions'])
        ->and($access->pathPrefixes)->toBe(['rules/engineering'])
        ->and($access->visibility)->toBe(VisibilityEnum::Public);

    $grants = brainGrantsFor($erin->principals()->sole());
    expect($grants)->toHaveCount(2)
        ->and($grants->map(fn (BrainGrantData $grant): array => [$grant->areas, $grant->pathPrefixes, $grant->visibility])->all())
        ->toEqualCanonicalizing([
            [['rules', 'decisions'], ['rules/engineering'], VisibilityEnum::Public],
            [['style'], [], VisibilityEnum::Internal],
        ]);
});

it('refuses an area the brain does not have and a folder that climbs out', function (): void {
    $this->actingAs($this->admin)->post(route('groups.store'), [
        'name' => 'Odd',
        'brain_scope' => 'organisation:'.$this->organisation->id,
        'brain_role' => 'member',
        'brain_areas' => ['nowhere'],
        'brain_path_prefix' => 'rules/../secrets',
    ])->assertSessionHasErrors(['brain_areas.0', 'brain_path_prefix']);
});

it('follows the group when it is deleted and restored, and when a user leaves it from the user form', function (): void {
    $dario = User::factory()->create();

    $this->actingAs($this->admin)->post(route('groups.store'), [
        'name' => 'Readers',
        'user_ids' => [$dario->public_id],
        'brain_scope' => 'organisation:'.$this->organisation->id,
        'brain_role' => 'guest',
    ])->assertRedirect();

    $group = UserGroup::query()->where('name', 'Readers')->sole();

    $this->actingAs($this->admin)->delete(route('groups.destroy', $group))->assertRedirect();
    expect(groupGrantOf($dario, $this->organisation->id))->toBeNull();

    $this->actingAs($this->admin)->post(route('groups.restore', $group))->assertRedirect();
    expect(groupGrantOf($dario, $this->organisation->id)?->role)->toBe(BrainRoleEnum::Guest);

    $this->actingAs($this->admin)->put(route('users.update', $dario), [
        'first_name' => $dario->first_name,
        'last_name' => $dario->last_name,
        'email' => $dario->email,
        'roles' => [RoleEnum::Reader->value],
        'is_active' => true,
        'group_ids' => [],
    ])->assertRedirect(route('users.index'))->assertSessionHasNoErrors();
    expect(groupGrantOf($dario, $this->organisation->id))->toBeNull();
});

it('refuses a scope outside the editor\'s organisation', function (): void {
    $elsewhere = Organisation::factory()->create();

    $this->actingAs($this->admin)->post(route('groups.store'), [
        'name' => 'Outsiders',
        'brain_scope' => 'organisation:'.$elsewhere->id,
        'brain_role' => 'owner',
    ])->assertSessionHasErrors('brain_scope');
});
