<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Enums\RoleEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\User;
use App\Notifications\OrganisationInvitationNotification;
use App\Services\PrincipalLifecycleService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

function invitationAdmin(): User
{
    $teamId = getPermissionsTeamId();

    return assignOrganisationRole(
        User::factory()->create(),
        RoleEnum::Admin->value,
        is_string($teamId) ? $teamId : null,
    );
}

it('stores a hashed token and emails the invitee without logging the plain token', function (): void {
    Notification::fake();

    $admin = invitationAdmin();
    $organisationId = Principal::query()->where('user_id', $admin->id)->value('organisation_id');

    $this->actingAs($admin)
        ->post(route('invitations.store'), [
            'email' => 'New.Member@Example.test',
            'roles' => [RoleEnum::Reader->value],
        ])
        ->assertRedirect(route('invitations.index'));

    $invitation = OrganisationInvitation::query()
        ->where('organisation_id', $organisationId)
        ->where('email', 'new.member@example.test')
        ->firstOrFail();

    expect($invitation->token_hash)->toHaveLength(64)
        ->and($invitation->roles)->toBe([RoleEnum::Reader->value])
        ->and($invitation->accepted_at)->toBeNull();

    Notification::assertSentOnDemand(OrganisationInvitationNotification::class);

    $activity = Activity::query()->where('event', 'organisation_invitation_created')->latest('id')->first();
    expect($activity)->not->toBeNull()
        ->and(json_encode($activity->properties))->not->toContain($invitation->token_hash)
        ->and($activity->properties->get('public_id'))->toBe($invitation->public_id);
});

it('shows unavailable for unknown and already-used tokens alike', function (): void {
    $admin = invitationAdmin();
    $organisationId = Principal::query()->where('user_id', $admin->id)->value('organisation_id');

    OrganisationInvitation::query()->create([
        'organisation_id' => $organisationId,
        'email' => 'used@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', 'already-used-token'),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
        'accepted_at' => now(),
    ]);

    $unknown = $this->get(route('invitations.accept', ['token' => 'no-such-token-here']));
    $used = $this->get(route('invitations.accept', ['token' => 'already-used-token']));

    $unknown->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('auth/accept-invitation')
        ->where('invitation.state', 'unavailable'));
    $used->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('auth/accept-invitation')
        ->where('invitation.state', 'unavailable'));
});

it('refuses to create an invitation that mixes super-admin with another role', function (): void {
    Notification::fake();
    $organisation = Organisation::factory()->create();
    $admin = grantInstanceSuperAdmin(User::factory()->create());
    app(GrantOrganisationAccessAction::class)->execute($admin, $organisation, BrainRoleEnum::Owner);

    $this->actingAs($admin)->from(route('invitations.index'))
        ->post(route('invitations.store'), [
            'email' => 'mixed-invitation@example.test',
            'roles' => [RoleEnum::SuperAdmin->value, RoleEnum::Reader->value],
        ])
        ->assertRedirect(route('invitations.index'))
        ->assertSessionHasErrors(['roles' => 'Select super-admin on its own.']);

    $this->assertDatabaseMissing('organisation_invitations', ['email' => 'mixed-invitation@example.test']);
    Notification::assertNothingSent();
});

it('explains why a stored mixed-role invitation is unavailable', function (): void {
    $organisation = Organisation::factory()->create();
    $admin = grantInstanceSuperAdmin(User::factory()->create());
    app(GrantOrganisationAccessAction::class)->execute($admin, $organisation, BrainRoleEnum::Owner);
    $plainToken = 'legacy-mixed-invite-token';
    $invitation = OrganisationInvitation::query()->create([
        'organisation_id' => $organisation->id,
        'email' => 'legacy-mixed@example.test',
        'roles' => [RoleEnum::SuperAdmin->value, RoleEnum::Reader->value],
        'token_hash' => hash('sha256', $plainToken),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);
    $acceptUrl = route('invitations.accept', ['token' => $plainToken]);
    $message = 'This invitation combines super-admin with other roles. Ask the sender for a new invitation.';

    $this->get($acceptUrl)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('auth/accept-invitation')
            ->where('invitation.state', 'unavailable')
            ->where('invitation.message', $message));

    $this->from($acceptUrl)->post(route('invitations.accept.store', ['token' => $plainToken]))
        ->assertRedirect($acceptUrl)
        ->assertSessionHasErrors(['invitation' => $message]);

    expect($invitation->fresh()->accepted_at)->toBeNull();
    $this->assertDatabaseMissing('users', ['email' => $invitation->email]);

    $invitee = User::factory()->create(['email' => $invitation->email, 'password' => null]);
    $this->actingAs($invitee)->get(route('invitations.passkey', ['token' => $plainToken]))
        ->assertRedirect($acceptUrl);

    $this->from($acceptUrl)->post(route('invitations.password', ['token' => $plainToken]), [
        'password' => 'correct-horse-battery',
        'password_confirmation' => 'correct-horse-battery',
    ])->assertRedirect($acceptUrl)
        ->assertSessionHasErrors(['invitation' => $message]);

    expect($invitee->fresh()->password)->toBeNull()
        ->and($invitation->fresh()->accepted_at)->toBeNull();
});

it('lets a new invitee accept, set a password, and land signed in', function (): void {
    $admin = invitationAdmin();
    $organisationId = Principal::query()->where('user_id', $admin->id)->value('organisation_id');
    $plainToken = 'plain-new-invitee-token-01';

    OrganisationInvitation::query()->create([
        'organisation_id' => $organisationId,
        'email' => 'newbie@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', $plainToken),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);

    $this->get(route('invitations.accept', ['token' => $plainToken]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/accept-invitation')
            ->where('invitation.state', 'accept'));

    $this->post(route('invitations.accept.store', ['token' => $plainToken]))
        ->assertRedirect(route('invitations.accept', ['token' => $plainToken]));

    $invitee = User::query()->where('email', 'newbie@example.test')->firstOrFail();
    expect($invitee->password)->toBeNull();

    $this->actingAs($invitee)
        ->get(route('invitations.accept', ['token' => $plainToken]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('invitation.state', 'credentials'));

    $this->actingAs($invitee)
        ->post(route('invitations.password', ['token' => $plainToken]), [
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])
        ->assertRedirect(route('dashboard'));

    expect($invitee->fresh()->password)->not->toBeNull()
        ->and(OrganisationInvitation::query()->where('token_hash', hash('sha256', $plainToken))->value('accepted_at'))
        ->not->toBeNull()
        ->and(Principal::query()->where('user_id', $invitee->id)->where('organisation_id', $organisationId)->exists())
        ->toBeTrue();
});

it('binds acceptance to the invited email', function (): void {
    $admin = invitationAdmin();
    $organisationId = Principal::query()->where('user_id', $admin->id)->value('organisation_id');
    $plainToken = 'plain-mismatch-token';

    OrganisationInvitation::query()->create([
        'organisation_id' => $organisationId,
        'email' => 'invitee@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', $plainToken),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);

    $other = User::factory()->create(['email' => 'other@example.test']);

    $this->actingAs($other)
        ->from(route('invitations.accept', ['token' => $plainToken]))
        ->post(route('invitations.accept.store', ['token' => $plainToken]))
        ->assertSessionHasErrors('invitation');

    expect(Principal::query()->where('user_id', $other->id)->where('organisation_id', $organisationId)->exists())->toBeFalse();
});

it('refuses a role the inviter cannot grant', function (): void {
    Notification::fake();

    $admin = invitationAdmin();

    $this->actingAs($admin)
        ->post(route('invitations.store'), [
            'email' => 'elevate@example.test',
            'roles' => [RoleEnum::SuperAdmin->value],
        ])
        ->assertSessionHasErrors('roles');

    expect(OrganisationInvitation::query()->where('email', 'elevate@example.test')->exists())->toBeFalse();
    Notification::assertNothingSent();
});

it('resends and revokes pending invitations', function (): void {
    Notification::fake();

    $admin = invitationAdmin();
    $organisation = Organisation::query()->findOrFail(
        Principal::query()->where('user_id', $admin->id)->value('organisation_id'),
    );

    $invitation = OrganisationInvitation::query()->create([
        'organisation_id' => $organisation->id,
        'email' => 'pending@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', 'resend-token'),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);
    $hashBefore = $invitation->token_hash;

    $this->actingAs($admin)
        ->put(route('invitations.update', $invitation))
        ->assertRedirect(route('invitations.index'));

    expect($invitation->fresh()->token_hash)->not->toBe($hashBefore);
    Notification::assertSentOnDemand(OrganisationInvitationNotification::class);

    $this->actingAs($admin)
        ->delete(route('invitations.destroy', $invitation))
        ->assertRedirect(route('invitations.index'));

    expect(OrganisationInvitation::query()->whereKey($invitation->id)->exists())->toBeFalse();
});

it('accepts an existing account and grants optional company scope', function (): void {
    $admin = invitationAdmin();
    $organisation = Organisation::query()->findOrFail(
        Principal::query()->where('user_id', $admin->id)->value('organisation_id'),
    );
    $company = Company::factory()->create(['organisation_id' => $organisation->id]);
    $invitee = User::factory()->create(['email' => 'existing@example.test']);
    $plainToken = 'existing-member-token';

    OrganisationInvitation::query()->create([
        'organisation_id' => $organisation->id,
        'email' => 'existing@example.test',
        'roles' => [RoleEnum::Reader->value],
        'company_id' => $company->id,
        'token_hash' => hash('sha256', $plainToken),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);

    $this->actingAs($invitee)
        ->get(route('invitations.accept', ['token' => $plainToken]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('invitation.state', 'accept'));

    $this->actingAs($invitee)
        ->post(route('invitations.accept.store', ['token' => $plainToken]))
        ->assertRedirect(route('dashboard'));

    expect(Principal::query()->where('user_id', $invitee->id)->where('organisation_id', $organisation->id)->exists())->toBeTrue()
        ->and(OrganisationInvitation::query()->where('token_hash', hash('sha256', $plainToken))->value('accepted_at'))->not->toBeNull();
});

it('lists pending invitations for an admin', function (): void {
    $admin = invitationAdmin();
    $organisationId = Principal::query()->where('user_id', $admin->id)->value('organisation_id');

    OrganisationInvitation::query()->create([
        'organisation_id' => $organisationId,
        'email' => 'listed@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', 'list-token'),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);

    $this->actingAs($admin)
        ->get(route('invitations.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/invitations/index')
            ->has('invitations', 1)
            ->where('invitations.0.email', 'listed@example.test'));
});

it('refuses a product outside the actor organisation', function (): void {
    Notification::fake();

    $admin = invitationAdmin();
    $otherOrganisation = Organisation::factory()->create();
    $otherCompany = Company::factory()->create(['organisation_id' => $otherOrganisation->id]);
    $otherProduct = Product::factory()->create(['company_id' => $otherCompany->id]);

    $this->actingAs($admin)
        ->post(route('invitations.store'), [
            'email' => 'scope@example.test',
            'roles' => [RoleEnum::Reader->value],
            'product_id' => $otherProduct->id,
        ])
        ->assertSessionHasErrors('product_id');

    Notification::assertNothingSent();
});

it('shows unavailable for expired invitations and refuses accept', function (): void {
    $admin = invitationAdmin();
    $organisationId = Principal::query()->where('user_id', $admin->id)->value('organisation_id');
    $plainToken = 'expired-invite-token';

    OrganisationInvitation::query()->create([
        'organisation_id' => $organisationId,
        'email' => 'expired@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', $plainToken),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->subHour(),
    ]);

    $this->get(route('invitations.accept', ['token' => $plainToken]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('invitation.state', 'unavailable'));

    $this->post(route('invitations.accept.store', ['token' => $plainToken]))
        ->assertSessionHasErrors('invitation');
});

it('asks an existing invitee to sign in when the guest visits the accept page', function (): void {
    $admin = invitationAdmin();
    $organisationId = Principal::query()->where('user_id', $admin->id)->value('organisation_id');
    User::factory()->create(['email' => 'known@example.test']);
    $plainToken = 'sign-in-required-token';

    OrganisationInvitation::query()->create([
        'organisation_id' => $organisationId,
        'email' => 'known@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', $plainToken),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);

    $this->get(route('invitations.accept', ['token' => $plainToken]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('invitation.state', 'sign-in')
            ->where('invitation.email', 'known@example.test'));

    $this->post(route('invitations.accept.store', ['token' => $plainToken]))
        ->assertRedirect(route('login'));
});

it('keeps a provisioned invitee on enrollment until credentials exist', function (): void {
    $admin = invitationAdmin();
    $organisationId = Principal::query()->where('user_id', $admin->id)->value('organisation_id');
    $plainToken = 'enrollment-guard-token';

    OrganisationInvitation::query()->create([
        'organisation_id' => $organisationId,
        'email' => 'enrolling@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', $plainToken),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);

    $this->post(route('invitations.accept.store', ['token' => $plainToken]))
        ->assertRedirect(route('invitations.accept', ['token' => $plainToken]));

    $this->get(route('dashboard'))
        ->assertRedirect(route('invitations.accept', ['token' => $plainToken]));
});

it('grants a product-scoped invitation for an existing member', function (): void {
    $admin = invitationAdmin();
    $organisation = Organisation::query()->findOrFail(
        Principal::query()->where('user_id', $admin->id)->value('organisation_id'),
    );
    $company = Company::factory()->create(['organisation_id' => $organisation->id]);
    $product = Product::factory()->create(['company_id' => $company->id]);
    $invitee = User::factory()->create(['email' => 'product-scope@example.test']);
    $plainToken = 'product-scope-token';

    OrganisationInvitation::query()->create([
        'organisation_id' => $organisation->id,
        'email' => 'product-scope@example.test',
        'roles' => [RoleEnum::Reader->value],
        'product_id' => $product->id,
        'token_hash' => hash('sha256', $plainToken),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);

    $this->actingAs($invitee)
        ->post(route('invitations.accept.store', ['token' => $plainToken]))
        ->assertRedirect(route('dashboard'));

    expect(Principal::query()->where('user_id', $invitee->id)->where('organisation_id', $organisation->id)->exists())->toBeTrue()
        ->and(OrganisationInvitation::query()->where('token_hash', hash('sha256', $plainToken))->value('accepted_at'))
        ->not->toBeNull();
});

it('refuses inviting someone who is already a member', function (): void {
    Notification::fake();

    $admin = invitationAdmin();
    $organisationId = Principal::query()->where('user_id', $admin->id)->value('organisation_id');
    $member = User::factory()->create(['email' => 'already-in@example.test']);
    assignOrganisationRole($member, RoleEnum::Reader->value, is_string($organisationId) ? $organisationId : null);

    $this->actingAs($admin)
        ->post(route('invitations.store'), [
            'email' => 'already-in@example.test',
            'roles' => [RoleEnum::Reader->value],
        ])
        ->assertSessionHasErrors('email');

    Notification::assertNothingSent();
});

it('invites with a company scope and completes via passkey', function (): void {
    Notification::fake();

    $admin = invitationAdmin();
    $organisation = Organisation::query()->findOrFail(
        Principal::query()->where('user_id', $admin->id)->value('organisation_id'),
    );
    $company = Company::factory()->create(['organisation_id' => $organisation->id]);

    $this->actingAs($admin)
        ->post(route('invitations.store'), [
            'email' => 'passkey-join@example.test',
            'roles' => [RoleEnum::Reader->value],
            'company_id' => $company->id,
        ])
        ->assertRedirect(route('invitations.index'));

    $invitation = OrganisationInvitation::query()
        ->where('email', 'passkey-join@example.test')
        ->firstOrFail();
    expect($invitation->company_id)->toBe($company->id);

    $plainToken = 'passkey-complete-token';
    $invitation->forceFill(['token_hash' => hash('sha256', $plainToken)])->save();

    auth()->logout();

    $this->post(route('invitations.accept.store', ['token' => $plainToken]))
        ->assertRedirect(route('invitations.accept', ['token' => $plainToken]));

    $invitee = User::query()->where('email', 'passkey-join@example.test')->firstOrFail();

    $this->actingAs($invitee)
        ->get(route('invitations.passkey', ['token' => $plainToken]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('auth/invitation-passkey'));

    $invitee->passkeys()->create([
        'name' => 'test-key',
        'credential_id' => 'credential-'.uniqid(),
        'credential' => ['type' => 'public-key'],
    ]);

    $this->actingAs($invitee)
        ->post(route('invitations.passkey.store', ['token' => $plainToken]))
        ->assertRedirect(route('dashboard'));

    expect($invitation->fresh()->accepted_at)->not->toBeNull();
});

it('refuses passkey completion without a registered passkey and password when already set', function (): void {
    $admin = invitationAdmin();
    $organisationId = Principal::query()->where('user_id', $admin->id)->value('organisation_id');
    $plainToken = 'credential-guard-token';

    OrganisationInvitation::query()->create([
        'organisation_id' => $organisationId,
        'email' => 'guards@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', $plainToken),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);

    $this->post(route('invitations.accept.store', ['token' => $plainToken]));
    $invitee = User::query()->where('email', 'guards@example.test')->firstOrFail();

    $this->actingAs($invitee)
        ->post(route('invitations.passkey.store', ['token' => $plainToken]))
        ->assertSessionHasErrors('invitation');

    $invitee->forceFill(['password' => 'already-set-password'])->save();

    $this->actingAs($invitee)
        ->post(route('invitations.password', ['token' => $plainToken]), [
            'password' => 'another-password-here',
            'password_confirmation' => 'another-password-here',
        ])
        ->assertSessionHasErrors('password');
});

it('redirects passkey page when the invitation is unavailable', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('invitations.passkey', ['token' => 'no-passkey-token']))
        ->assertRedirect(route('invitations.accept', ['token' => 'no-passkey-token']));
});

it('revokes pending invitations when the inviter account is deactivated', function (): void {
    $admin = invitationAdmin();
    $organisationId = Principal::query()->where('user_id', $admin->id)->value('organisation_id');

    $invitation = OrganisationInvitation::query()->create([
        'organisation_id' => $organisationId,
        'email' => 'offboard-inviter@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', 'offboard-inviter-token'),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);

    $admin->forceFill(['is_active' => false])->save();

    expect(OrganisationInvitation::query()->whereKey($invitation->id)->exists())->toBeFalse()
        ->and(Activity::query()->where('event', 'organisation_invitation_revoked')->where('properties->reason', 'inviter_offboarded')->exists())->toBeTrue();
});

it('revokes pending invitations when the inviter membership is deactivated', function (): void {
    $admin = invitationAdmin();
    $organisationId = Principal::query()->where('user_id', $admin->id)->value('organisation_id');
    $principal = Principal::query()->where('user_id', $admin->id)->where('organisation_id', $organisationId)->firstOrFail();

    $invitation = OrganisationInvitation::query()->create([
        'organisation_id' => $organisationId,
        'email' => 'offboard-principal@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', 'offboard-principal-token'),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);

    $principal->forceFill(['deactivated_at' => now()])->save();

    expect(OrganisationInvitation::query()->whereKey($invitation->id)->exists())->toBeFalse();
});

it('revokes pending invitations through principal lifecycle deactivation', function (): void {
    $admin = invitationAdmin();
    $organisationId = Principal::query()->where('user_id', $admin->id)->value('organisation_id');
    $principal = Principal::query()->where('user_id', $admin->id)->where('organisation_id', $organisationId)->firstOrFail();

    $invitation = OrganisationInvitation::query()->create([
        'organisation_id' => $organisationId,
        'email' => 'lifecycle-revoke@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', 'lifecycle-revoke-token'),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);

    app(PrincipalLifecycleService::class)->deactivate($principal);

    expect(OrganisationInvitation::query()->whereKey($invitation->id)->exists())->toBeFalse();
});

it('lets a former member accept a fresh invitation and reactivates membership', function (): void {
    $admin = invitationAdmin();
    $organisation = Organisation::query()->findOrFail(
        Principal::query()->where('user_id', $admin->id)->value('organisation_id'),
    );
    $former = assignOrganisationRole(User::factory()->create(['email' => 'return@example.test']), RoleEnum::Reader->value, $organisation->id);
    Principal::query()->where('user_id', $former->id)->update(['deactivated_at' => now()]);

    $plainToken = 'return-member-token';
    OrganisationInvitation::query()->create([
        'organisation_id' => $organisation->id,
        'email' => 'return@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', $plainToken),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);

    $this->actingAs($former)
        ->post(route('invitations.accept.store', ['token' => $plainToken]))
        ->assertRedirect(route('dashboard'));

    expect(
        Principal::query()
            ->where('user_id', $former->id)
            ->where('organisation_id', $organisation->id)
            ->active()
            ->exists(),
    )->toBeTrue();
});

it('reactivates a former member under the credential lock order: the mutex first, then the member\'s principal rows', function (): void {
    $admin = invitationAdmin();
    $organisation = Organisation::query()->findOrFail(
        Principal::query()->where('user_id', $admin->id)->value('organisation_id'),
    );
    $former = assignOrganisationRole(User::factory()->create(['email' => 'locked-return@example.test']), RoleEnum::Reader->value, $organisation->id);
    $principalId = Principal::query()->where('user_id', $former->id)->where('organisation_id', $organisation->id)->value('id');
    Principal::query()->whereKey($principalId)->update(['deactivated_at' => now()]);
    OrganisationInvitation::query()->create([
        'organisation_id' => $organisation->id,
        'email' => 'locked-return@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', 'locked-return-token'),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
    });

    $this->actingAs($former)
        ->post(route('invitations.accept.store', ['token' => 'locked-return-token']))
        ->assertRedirect(route('dashboard'));

    $sql = array_column($queries, 'sql');
    $firstMutex = collect($sql)->search(fn (string $query): bool => str_contains($query, '"access_locks"'));
    // lockPendingInvitation's first locking read: the invitation's organisation row.
    $firstInvitationLock = collect($sql)->search(fn (string $query): bool => str_starts_with($query, 'select exists(select * from "organisations"'));
    $principalLock = collect($queries)->first(fn (array $query): bool => preg_match('/^select "principals"\.\* from "principals" where "id" in \(.*\) order by "id" asc/', $query['sql']) === 1);

    expect($firstMutex)->not->toBeFalse()
        ->and($firstInvitationLock)->not->toBeFalse()
        ->and($firstMutex)->toBeLessThan($firstInvitationLock)
        ->and($principalLock['bindings'] ?? null)->toBe([$principalId])
        ->and(Principal::query()->whereKey($principalId)->value('deactivated_at'))->toBeNull();
});

it('searches and continues invitation product choices within the organisation', function (): void {
    $admin = invitationAdmin();
    $organisationId = Principal::query()->where('user_id', $admin->id)->value('organisation_id');
    $company = Company::factory()->create(['organisation_id' => $organisationId]);
    $products = Product::factory()->for($company)->count(27)->create(['name' => 'Invitation match']);
    Product::factory()->for($company)->create(['name' => 'Other choice']);
    $literal = Product::factory()->for($company)->create(['name' => 'Match 100%_']);
    Product::factory()->for($company)->create(['name' => 'Match 100 percent']);
    Product::factory()->create(['name' => 'Invitation match']);
    $url = route('invitations.index', ['options' => 'product', 'search' => 'Invitation match']);

    $first = $this->actingAs($admin)->getJson($url)->assertOk()->assertJsonCount(25, 'data');
    $second = $this->getJson($first->json('next_page_url'))->assertOk()->assertJsonCount(2, 'data');

    expect(array_column([...$first->json('data'), ...$second->json('data')], 'id'))->toEqualCanonicalizing($products->modelKeys())
        ->and($second->json('next_cursor'))->toBeNull();

    $this->getJson(route('invitations.index', ['options' => 'product', 'search' => '%_']))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $literal->id);
});
