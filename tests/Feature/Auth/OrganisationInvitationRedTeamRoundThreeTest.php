<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\Principal;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Spatie\Activitylog\Models\Activity;

/* Round-three red-team probes for PR #502 (head bb804e8). A failing probe is a finding. */

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

/** @return array{0: User, 1: Organisation, 2: User} */
function r3Setup(string $token, string $role = 'admin'): array
{
    $admin = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin->value);
    $organisation = Organisation::query()->findOrFail(Principal::query()->where('user_id', $admin->id)->value('organisation_id'));
    $invitee = User::factory()->create(['email' => $token.'@example.test']);
    OrganisationInvitation::query()->create([
        'organisation_id' => $organisation->id,
        'email' => $token.'@example.test',
        'roles' => [$role],
        'token_hash' => hash('sha256', $token),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);

    return [$admin, $organisation, $invitee];
}

it('R3 a deactivated inviter can no longer grant through a pending invitation', function (): void {
    [$admin, $organisation, $invitee] = r3Setup('r3-token');
    $admin->forceFill(['is_active' => false])->save();

    $this->actingAs($invitee)->post(route('invitations.accept.store', ['token' => 'r3-token']));

    setPermissionsTeamId($organisation->id);
    expect($invitee->fresh()->getRoleNames()->all())->not->toContain(RoleEnum::Admin->value);
});

it('R4 an inviter removed from the organisation can no longer grant through a pending invitation', function (): void {
    [$admin, $organisation, $invitee] = r3Setup('r4-token');
    Principal::query()->where('user_id', $admin->id)->where('organisation_id', $organisation->id)->update(['deactivated_at' => now()]);

    $this->actingAs($invitee)->post(route('invitations.accept.store', ['token' => 'r4-token']));

    setPermissionsTeamId($organisation->id);
    expect($invitee->fresh()->getRoleNames()->all())->not->toContain(RoleEnum::Admin->value);
});

it('R5 the request stays authenticated as the invitee after the inviter-as-actor role write', function (): void {
    [$admin, , $invitee] = r3Setup('r5-token');

    $this->actingAs($invitee)->post(route('invitations.accept.store', ['token' => 'r5-token']))->assertRedirect(route('dashboard'));

    expect(auth()->id())->toBe($invitee->id)
        ->and(Activity::query()->where('event', 'organisation_invitation_accepted')->value('causer_id'))->toEqual($invitee->id);
});

it('R6 a guest accepting a new-email invitation ends up signed in as the invitee, never the inviter', function (): void {
    $admin = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin->value);
    $organisation = Organisation::query()->findOrFail(Principal::query()->where('user_id', $admin->id)->value('organisation_id'));
    OrganisationInvitation::query()->create([
        'organisation_id' => $organisation->id,
        'email' => 'r6@example.test',
        'roles' => [RoleEnum::Admin->value],
        'token_hash' => hash('sha256', 'r6-token'),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);

    $this->post(route('invitations.accept.store', ['token' => 'r6-token']));
    $this->post(route('invitations.password', ['token' => 'r6-token']), [
        'password' => 'Correct-Horse-9-Battery!',
        'password_confirmation' => 'Correct-Horse-9-Battery!',
    ])->assertRedirect(route('dashboard'));

    $invitee = User::query()->where('email', 'r6@example.test')->firstOrFail();
    setPermissionsTeamId($organisation->id);
    expect(auth()->id())->toBe($invitee->id)
        ->and($invitee->fresh()->getRoleNames()->all())->toContain(RoleEnum::Admin->value);
});

it('R7 an offboarded passwordless account (no memberships left) is not resumed as a shell by a link', function (): void {
    [$admin, $organisation] = r3Setup('r7-unused');
    $former = assignOrganisationRole(User::factory()->create(['email' => 'former@example.test']), RoleEnum::Reader->value);
    $former->forceFill(['password' => null])->save();
    Principal::query()->where('user_id', $former->id)->update(['deactivated_at' => now()]);
    OrganisationInvitation::query()->create([
        'organisation_id' => $organisation->id,
        'email' => 'former@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', 'r7-token'),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);

    $this->post(route('invitations.accept.store', ['token' => 'r7-token']));

    $this->assertGuest();
});

it('R8 a former member (membership deactivated) can be invited back', function (): void {
    [$admin, $organisation] = r3Setup('r8-unused');
    $former = assignOrganisationRole(User::factory()->create(['email' => 'back@example.test']), RoleEnum::Reader->value, $organisation->id);
    Principal::query()->where('user_id', $former->id)->update(['deactivated_at' => now()]);

    $this->actingAs($admin)
        ->post(route('invitations.store'), ['email' => 'back@example.test', 'roles' => [RoleEnum::Reader->value]])
        ->assertSessionHasNoErrors();
});
