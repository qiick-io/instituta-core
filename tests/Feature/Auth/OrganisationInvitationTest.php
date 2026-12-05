<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\User;
use App\Notifications\OrganisationInvitationNotification;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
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
