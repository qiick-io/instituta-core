<?php

declare(strict_types=1);

use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\RoleEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\Principal;
use App\Models\User;
use App\Services\PrincipalLifecycleService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

/* Round-four red-team probes for PR #502 (head 8d0ae38). A failing probe is a finding. */

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

/** @return array{0: User, 1: Organisation} */
function r4Org(): array
{
    $admin = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin->value);

    return [$admin, Organisation::query()->findOrFail(Principal::query()->where('user_id', $admin->id)->value('organisation_id'))];
}

function r4Invite(Organisation $organisation, User $inviter, string $email, string $token, string $role = 'reader', array $extra = []): OrganisationInvitation
{
    return OrganisationInvitation::query()->create(array_merge([
        'organisation_id' => $organisation->id,
        'email' => $email,
        'roles' => [$role],
        'token_hash' => hash('sha256', $token),
        'invited_by_user_id' => $inviter->id,
        'expires_at' => now()->addDay(),
    ], $extra));
}

function r4Offboard(User $user, Organisation $organisation): void
{
    app(PrincipalLifecycleService::class)->deactivate(
        Principal::query()->where('user_id', $user->id)->where('organisation_id', $organisation->id)->firstOrFail(),
    );
}

it('Q1 offboarding a member also kills a leftover invitation addressed to them', function (): void {
    [$admin, $organisation] = r4Org();
    r4Invite($organisation, $admin, 'leftover@example.test', 'q1-token', RoleEnum::Admin->value);

    // Added directly while the invitation was still pending, then offboarded.
    $member = assignOrganisationRole(User::factory()->create(['email' => 'leftover@example.test']), RoleEnum::Reader->value, $organisation->id);
    r4Offboard($member, $organisation);

    $this->actingAs($member)->post(route('invitations.accept.store', ['token' => 'q1-token']));

    expect(Principal::query()->where('user_id', $member->id)->where('organisation_id', $organisation->id)->active()->exists())->toBeFalse();
});

it('Q2 a product-scoped re-invite does not bring back the old organisation-wide grant', function (): void {
    [$admin, $organisation] = r4Org();
    $company = Company::factory()->create(['organisation_id' => $organisation->id]);
    $member = assignOrganisationRole(User::factory()->create(['email' => 'back@example.test']), RoleEnum::Reader->value, $organisation->id);
    $principal = Principal::query()->where('user_id', $member->id)->where('organisation_id', $organisation->id)->firstOrFail();
    $before = brainGrantsFor($principal)->map(fn ($g) => $g->scopeType->value)->all();
    r4Offboard($member, $organisation);

    r4Invite($organisation, $admin, 'back@example.test', 'q2-token', RoleEnum::Reader->value, ['company_id' => $company->id]);
    $this->actingAs($member)->post(route('invitations.accept.store', ['token' => 'q2-token']))->assertRedirect(route('dashboard'));

    $scopes = brainGrantsFor($principal->fresh())->map(fn ($g) => $g->scopeType->value)->all();
    expect($scopes)->not->toContain(ScopeTypeEnum::Organisation->value);
});

it('Q3 an admin-deactivated membership is not silently restored by accept', function (): void {
    [$admin, $organisation] = r4Org();
    $member = assignOrganisationRole(User::factory()->create(['email' => 'suspended@example.test']), RoleEnum::Reader->value, $organisation->id);
    Principal::query()->where('user_id', $member->id)->where('organisation_id', $organisation->id)
        ->update(['deactivated_at' => now(), 'deactivation_reason' => 'admin']);

    r4Invite($organisation, $admin, 'suspended@example.test', 'q3-token');
    $response = $this->actingAs($member)->post(route('invitations.accept.store', ['token' => 'q3-token']));

    expect(Principal::query()->where('user_id', $member->id)->where('organisation_id', $organisation->id)->active()->exists())->toBeFalse();
});

it('Q4 deactivating the inviter through the admin user update revokes their pending invitations', function (): void {
    [$admin, $organisation] = r4Org();
    $superAdmin = grantInstanceSuperAdmin(User::factory()->create());
    grantInstanceSuperAdmin(User::factory()->create());
    $inviter = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin->value, $organisation->id);
    r4Invite($organisation, $inviter, 'q4@example.test', 'q4-token');

    $inviter->forceFill(['is_active' => false])->save();

    expect(OrganisationInvitation::query()->where('invited_by_user_id', $inviter->id)->count())->toBe(0);
});

it('Q5 offboarding the inviter revokes their pending invitations and the accept refuses', function (): void {
    [$admin, $organisation] = r4Org();
    $inviter = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin->value, $organisation->id);
    $invitee = User::factory()->create(['email' => 'q5@example.test']);
    r4Invite($organisation, $inviter, 'q5@example.test', 'q5-token', RoleEnum::Admin->value);

    r4Offboard($inviter, $organisation);

    expect(OrganisationInvitation::query()->where('invited_by_user_id', $inviter->id)->count())->toBe(0);
    $this->actingAs($invitee)->post(route('invitations.accept.store', ['token' => 'q5-token']))->assertSessionHasErrors('invitation');
});

it('Q6 a mass (query-builder) principal deactivation still blocks the inviter at accept time', function (): void {
    [$admin, $organisation] = r4Org();
    $inviter = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin->value, $organisation->id);
    $invitee = User::factory()->create(['email' => 'q6@example.test']);
    r4Invite($organisation, $inviter, 'q6@example.test', 'q6-token', RoleEnum::Admin->value);

    Principal::query()->where('user_id', $inviter->id)->update(['deactivated_at' => now(), 'deactivation_reason' => 'expired']);

    $this->actingAs($invitee)->post(route('invitations.accept.store', ['token' => 'q6-token']))->assertSessionHasErrors('invitation');
});
