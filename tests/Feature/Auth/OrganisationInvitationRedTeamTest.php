<?php

declare(strict_types=1);

use App\Actions\AcceptOrganisationInvitationAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Enums\RoleEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\Principal;
use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\InstanceSuperAdminGroupService;
use App\Services\Authorization\PermissionsTeamContextService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Laravel\AccessContext;
use Qiick\Access\Resources\SyncResourceRolesAction;
use Spatie\Activitylog\Models\Activity;

/*
 * Red-team probes for PR #502. Each probe asserts the SECURE behaviour, so a failing
 * probe is a finding.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

function rtAdmin(?string $organisationId = null): User
{
    return assignOrganisationRole(User::factory()->create(), RoleEnum::Admin->value, $organisationId);
}

function rtOrganisationOf(User $user): Organisation
{
    return Organisation::query()->findOrFail(Principal::query()->where('user_id', $user->id)->value('organisation_id'));
}

/** @param list<string> $roles */
function rtInvite(Organisation $organisation, User $inviter, string $email, string $token, array $roles = ['reader'], array $extra = []): OrganisationInvitation
{
    return OrganisationInvitation::query()->create(array_merge([
        'organisation_id' => $organisation->id,
        'email' => $email,
        'roles' => $roles,
        'token_hash' => hash('sha256', $token),
        'invited_by_user_id' => $inviter->id,
        'expires_at' => now()->addDay(),
    ], $extra));
}

function rtIsSuperAdmin(User $user): bool
{
    return app(EffectivePermissionResolverService::class)->isSuperAdmin($user->fresh());
}

it('P1 keeps instance super-admin when a super-admin accepts a reader invitation elsewhere', function (): void {
    $admin = rtAdmin();
    $organisation = rtOrganisationOf($admin);
    grantInstanceSuperAdmin(User::factory()->create()); // not the last super-admin
    $superAdmin = grantInstanceSuperAdmin(User::factory()->create(['email' => 'root@example.test']));
    expect(rtIsSuperAdmin($superAdmin))->toBeTrue();

    rtInvite($organisation, $admin, 'root@example.test', 'p1-token-super-admin');

    $this->actingAs($superAdmin)->post(route('invitations.accept.store', ['token' => 'p1-token-super-admin']));

    expect(rtIsSuperAdmin($superAdmin))->toBeTrue();
});

it('P2 does not let a stale invitation raise the role of someone already a member', function (): void {
    $admin = rtAdmin();
    $organisation = rtOrganisationOf($admin);
    $invitee = User::factory()->create(['email' => 'stale@example.test']);
    rtInvite($organisation, $admin, 'stale@example.test', 'p2-token-stale-admin', [RoleEnum::Admin->value]);

    // The admin then adds the person directly as a reader instead of revoking the invite.
    assignOrganisationRole($invitee, RoleEnum::Reader->value, $organisation->id);

    $this->actingAs($invitee)->post(route('invitations.accept.store', ['token' => 'p2-token-stale-admin']));

    setPermissionsTeamId($organisation->id);
    expect($invitee->fresh()->getRoleNames()->all())->not->toContain(RoleEnum::Admin->value);
});

it('P3 re-checks the inviter authority at accept time (inviter demoted before accept)', function (): void {
    $admin = rtAdmin();
    $organisation = rtOrganisationOf($admin);
    $invitee = User::factory()->create(['email' => 'p3@example.test']);
    rtInvite($organisation, $admin, 'p3@example.test', 'p3-token-demoted', [RoleEnum::Admin->value]);

    setPermissionsTeamId($organisation->id);
    $readerRole = Role::findByName(RoleEnum::Reader->value);
    app(BrainGrantGovernanceService::class)->provision(
        fn () => app(SyncResourceRolesAction::class)->execute($admin, [(int) $readerRole->getKey()], $organisation->id, isProvisioning: true),
    );

    $this->actingAs($invitee)->post(route('invitations.accept.store', ['token' => 'p3-token-demoted']));

    setPermissionsTeamId($organisation->id);
    expect($invitee->fresh()->getRoleNames()->all())->not->toContain(RoleEnum::Admin->value);
});

it('P4 refuses super-admin in an invitation from an organisation admin', function (): void {
    $admin = rtAdmin();

    $this->actingAs($admin)
        ->post(route('invitations.store'), ['email' => 'p4@example.test', 'roles' => [RoleEnum::SuperAdmin->value]])
        ->assertSessionHasErrors('roles.0');

    expect(OrganisationInvitation::query()->count())->toBe(0);
});

it('uses the verified inviter for instance membership and restores the invitee for the acceptance audit', function (): void {
    $organisation = Organisation::factory()->create();
    $inviter = grantInstanceSuperAdmin(User::factory()->create());
    app(GrantOrganisationAccessAction::class)->execute($inviter, $organisation, BrainRoleEnum::Owner);
    $invitee = User::factory()->create();
    $token = 'p4-authorized-instance-invitation';
    rtInvite($organisation, $inviter, $invitee->email, $token, [RoleEnum::SuperAdmin->value]);

    $this->actingAs($invitee);
    app(AcceptOrganisationInvitationAction::class)->execute($token, $invitee);

    $this->assertAuthenticatedAs($invitee);
    expect(rtIsSuperAdmin($invitee))->toBeTrue();
    $this->assertDatabaseHas('activity_log', ['event' => 'organisation_invitation_accepted', 'causer_id' => (string) $invitee->id]);
});

it('refuses a super-admin invitation after the inviter loses instance super-admin membership', function (): void {
    $organisation = Organisation::factory()->create();
    $inviter = grantInstanceSuperAdmin(User::factory()->create());
    $admin = grantInstanceSuperAdmin(User::factory()->create());
    app(GrantOrganisationAccessAction::class)->execute($inviter, $organisation, BrainRoleEnum::Owner);
    $invitee = User::factory()->create();
    $token = 'p4-former-instance-admin';
    $invitation = rtInvite($organisation, $inviter, $invitee->email, $token, [RoleEnum::SuperAdmin->value]);

    $this->actingAs($admin);
    $context = app(AccessContext::class);
    $context->push(new ActorContextData(ActorKindEnum::WebSession, $admin));

    try {
        app(InstanceSuperAdminGroupService::class)->revoke($inviter);
    } finally {
        $context->pop();
    }

    $this->actingAs($invitee);
    expect(fn () => app(AcceptOrganisationInvitationAction::class)->execute($token, $invitee))
        ->toThrow(ValidationException::class, 'This invitation is no longer available.');
    expect($invitation->fresh()->accepted_at)->toBeNull()
        ->and(rtIsSuperAdmin($invitee))->toBeFalse()
        ->and($invitee->principals()->exists())->toBeFalse();
});

it('P5 provisionInvitee never hands back an existing account (TOCTOU login as existing user)', function (): void {
    $admin = rtAdmin();
    $organisation = rtOrganisationOf($admin);
    $victim = User::factory()->create(['email' => 'victim@example.test']);
    rtInvite($organisation, $admin, 'victim@example.test', 'p5-token-toctou');

    // The controller checks "no account" first; an account created in between is returned and logged in.
    $returned = null;
    try {
        $returned = app(AcceptOrganisationInvitationAction::class)->provisionInvitee('p5-token-toctou');
    } catch (ValidationException) {
    }

    expect($returned?->id)->not->toBe($victim->id);
});

it('P6 does not create a duplicate account or sign a guest in when the existing email differs in case', function (): void {
    $admin = rtAdmin();
    $organisation = rtOrganisationOf($admin);
    $victim = User::factory()->create(['email' => 'Victim.Case@Example.test']);
    rtInvite($organisation, $admin, 'victim.case@example.test', 'p6-token-case');

    $this->post(route('invitations.accept.store', ['token' => 'p6-token-case']));

    expect(User::query()->whereRaw('lower(email) = ?', ['victim.case@example.test'])->count())->toBe(1);
    $this->assertGuest();
})->skip(fn () => false);

it('P7 requires a password or passkey before the invitation is consumed (re-POST accept as shell)', function (): void {
    $admin = rtAdmin();
    $organisation = rtOrganisationOf($admin);
    rtInvite($organisation, $admin, 'shell@example.test', 'p7-token-shell');

    $this->post(route('invitations.accept.store', ['token' => 'p7-token-shell']));
    $this->assertAuthenticated();

    // Shell user (no password, no passkey) posts the accept form again.
    $this->post(route('invitations.accept.store', ['token' => 'p7-token-shell']));

    $shell = User::query()->where('email', 'shell@example.test')->firstOrFail();
    expect($shell->password)->toBeNull()
        ->and(OrganisationInvitation::query()->where('email', 'shell@example.test')->value('accepted_at'))->toBeNull();
});

it('P8 an abandoned shell account can still finish after a resend', function (): void {
    $admin = rtAdmin();
    $organisation = rtOrganisationOf($admin);
    $invitation = rtInvite($organisation, $admin, 'abandon@example.test', 'p8-token-first');

    $this->post(route('invitations.accept.store', ['token' => 'p8-token-first']));
    auth()->logout();
    $this->flushSession();

    $invitation->forceFill(['token_hash' => hash('sha256', 'p8-token-second')])->save();

    $this->get(route('invitations.accept', ['token' => 'p8-token-second']))
        ->assertInertia(fn ($page) => $page->where('invitation.state', 'accept'));
});

it('P9 does not keep a password when the invitation is already gone', function (): void {
    $admin = rtAdmin();
    $organisation = rtOrganisationOf($admin);
    $invitation = rtInvite($organisation, $admin, 'p9@example.test', 'p9-token');

    $this->post(route('invitations.accept.store', ['token' => 'p9-token']));
    $invitation->delete(); // revoked while the invitee is on the credentials step

    $this->post(route('invitations.password', ['token' => 'p9-token']), [
        'password' => 'Correct-Horse-9-Battery!',
        'password_confirmation' => 'Correct-Horse-9-Battery!',
    ]);

    expect(User::query()->where('email', 'p9@example.test')->value('password'))->toBeNull();
});

it('P10 single use: a second accept with the same token fails', function (): void {
    $admin = rtAdmin();
    $organisation = rtOrganisationOf($admin);
    $invitee = User::factory()->create(['email' => 'p10@example.test']);
    rtInvite($organisation, $admin, 'p10@example.test', 'p10-token');

    $this->actingAs($invitee)->post(route('invitations.accept.store', ['token' => 'p10-token']))->assertRedirect(route('dashboard'));
    $this->actingAs($invitee)->post(route('invitations.accept.store', ['token' => 'p10-token']))->assertSessionHasErrors('invitation');
});

it('P11 resend rotates the token and revoke kills it', function (): void {
    $admin = rtAdmin();
    $organisation = rtOrganisationOf($admin);
    $invitee = User::factory()->create(['email' => 'p11@example.test']);
    $invitation = rtInvite($organisation, $admin, 'p11@example.test', 'p11-token-old');

    $this->actingAs($admin)->put(route('invitations.update', $invitation));
    $this->actingAs($invitee)->post(route('invitations.accept.store', ['token' => 'p11-token-old']))->assertSessionHasErrors('invitation');

    $this->actingAs($admin)->delete(route('invitations.destroy', $invitation->fresh()));
    expect(OrganisationInvitation::query()->count())->toBe(0);
});

it('P12 cross-organisation admins cannot resend, revoke or scope into another organisation', function (): void {
    $adminA = rtAdmin();
    $organisationA = rtOrganisationOf($adminA);
    $invitation = rtInvite($organisationA, $adminA, 'p12@example.test', 'p12-token');

    $adminB = rtAdmin();
    $foreignCompany = Company::factory()->create(['organisation_id' => $organisationA->id]);

    $this->actingAs($adminB)->put(route('invitations.update', $invitation))->assertNotFound();
    $this->actingAs($adminB)->delete(route('invitations.destroy', $invitation))->assertNotFound();
    $this->actingAs($adminB)
        ->post(route('invitations.store'), ['email' => 'x@example.test', 'roles' => ['reader'], 'company_id' => $foreignCompany->id])
        ->assertSessionHasErrors('company_id');
    expect(OrganisationInvitation::query()->count())->toBe(1);
});

it('P13 unknown, expired, revoked and used tokens look identical to a guest', function (): void {
    $admin = rtAdmin();
    $organisation = rtOrganisationOf($admin);
    rtInvite($organisation, $admin, 'e@example.test', 'p13-expired', ['reader'], ['expires_at' => now()->subMinute()]);
    rtInvite($organisation, $admin, 'u@example.test', 'p13-used', ['reader'], ['accepted_at' => now()]);

    $bodies = [];
    foreach (['p13-unknown', 'p13-expired', 'p13-used'] as $token) {
        $get = $this->get(route('invitations.accept', ['token' => $token]));
        $post = $this->post(route('invitations.accept.store', ['token' => $token]));
        $bodies[] = [$get->status(), $get->viewData('page')['props']['invitation'], $post->status(), json_encode(session('errors'))];
    }

    expect($bodies[1])->toBe($bodies[0])->and($bodies[2])->toBe($bodies[0]);
});

it('P14 throttles the public accept routes', function (): void {
    $statuses = [];
    for ($i = 0; $i < 12; $i++) {
        $statuses[] = $this->get(route('invitations.accept', ['token' => 'p14-guess-'.$i]))->status();
    }

    expect($statuses)->toContain(429);
});

it('P15 rotates the session id on the post-accept login', function (): void {
    $admin = rtAdmin();
    $organisation = rtOrganisationOf($admin);
    rtInvite($organisation, $admin, 'p15@example.test', 'p15-token');

    $this->startSession();
    $before = session()->getId();
    $this->post(route('invitations.accept.store', ['token' => 'p15-token']));

    expect(session()->getId())->not->toBe($before);
});

it('P16 accept routes sit behind CSRF (web group, not excepted)', function (): void {
    foreach (['invitations.accept.store', 'invitations.password', 'invitations.passkey.store'] as $name) {
        $middleware = app('router')->getRoutes()->getByName($name)->gatherMiddleware();
        expect($middleware)->toContain('web');
    }
});

it('P17 never writes the plain token to logs, the activity log or the referrer', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.json_encode($event->context);
    });

    $admin = rtAdmin();
    $organisation = rtOrganisationOf($admin);
    rtInvite($organisation, $admin, 'p17@example.test', 'p17-secret-token-value');

    $response = $this->get(route('invitations.accept', ['token' => 'p17-secret-token-value']));
    $this->post(route('invitations.accept.store', ['token' => 'p17-secret-token-value']));
    $this->post(route('invitations.password', ['token' => 'p17-secret-token-value']), [
        'password' => 'Correct-Horse-9-Battery!',
        'password_confirmation' => 'Correct-Horse-9-Battery!',
    ]);

    expect(implode("\n", $logged))->not->toContain('p17-secret-token-value')
        ->and(Activity::query()->get()->toJson())->not->toContain('p17-secret-token-value')
        ->and($response->headers->get('Referrer-Policy'))->toBeIn(['no-referrer', 'same-origin', 'strict-origin', 'strict-origin-when-cross-origin']);
});

it('P18 keeps the plain token out of the persisted queue payload', function (): void {
    config(['queue.default' => 'database']);
    $admin = rtAdmin();

    $this->actingAs($admin)->post(route('invitations.store'), ['email' => 'p18@example.test', 'roles' => ['reader']]);

    $payloads = DB::table('jobs')->pluck('payload')->implode("\n");
    expect($payloads)->not->toMatch('#invitations\\\\?/[A-Za-z0-9]{40}#');
});

it('P19 functional: an admin-role invitation can actually be accepted', function (): void {
    $admin = rtAdmin();
    $organisation = rtOrganisationOf($admin);
    $invitee = User::factory()->create(['email' => 'p19@example.test']);
    rtInvite($organisation, $admin, 'p19@example.test', 'p19-token-admin', [RoleEnum::Admin->value]);

    $this->actingAs($invitee)
        ->post(route('invitations.accept.store', ['token' => 'p19-token-admin']))
        ->assertRedirect(route('dashboard'));

    setPermissionsTeamId($organisation->id);
    expect($invitee->fresh()->getRoleNames()->all())->toContain(RoleEnum::Admin->value);
});

it('R1 an invitation link does not sign a guest into an existing credential-less member of another organisation', function (): void {
    $adminA = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin->value);
    $organisationA = Organisation::query()->findOrFail(Principal::query()->where('user_id', $adminA->id)->value('organisation_id'));

    // Passwordless (SSO-style, migration allows null) member of organisation B.
    $memberB = assignOrganisationRole(User::factory()->create(['email' => 'sso@example.test']), RoleEnum::Reader->value);
    $memberB->forceFill(['password' => null])->save();

    OrganisationInvitation::query()->create([
        'organisation_id' => $organisationA->id,
        'email' => 'sso@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', 'r1-token'),
        'invited_by_user_id' => $adminA->id,
        'expires_at' => now()->addDay(),
    ]);

    $this->post(route('invitations.accept.store', ['token' => 'r1-token']));

    $this->assertGuest();
});

it('R2 provisioning mode still enforces the signed-in actor role ceiling (shared governance invariant)', function (): void {
    $reader = assignOrganisationRole(User::factory()->create(), RoleEnum::Reader->value);
    $organisationId = Principal::query()->where('user_id', $reader->id)->value('organisation_id');
    $target = User::factory()->create();
    $adminRoleId = (int) Role::query()->where('name', RoleEnum::Admin->value)->whereNull('organisation_id')->value('id');

    $this->actingAs($reader);
    app(PermissionsTeamContextService::class)->setOrganisation($organisationId);

    expect(fn () => app(BrainGrantGovernanceService::class)->provision(
        fn () => app(SyncResourceRolesAction::class)->execute($target, [$adminRoleId], $organisationId, isProvisioning: true),
    ))->toThrow(AuthorizationException::class);
});
