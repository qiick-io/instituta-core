<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Jobs\RetryAccountMcpOAuthRevocationJob;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Notifications\AccountConfirmationChangedNotification;
use App\Services\Authorization\EffectivePermissionResolverService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\McpOAuth\Actions\RevokeUserOAuthGrantsAction;
use Qiick\McpOAuth\Contracts\AccountGrantStoreContract;
use Qiick\McpOAuth\Contracts\GrantStoreContract;

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

/**
 * A user of the test's organisation: the first call creates it, later calls join it, so the admin
 * and the users it manages are members of one organisation (#434 scopes Users to it).
 */
function managedUser(RoleEnum $role = RoleEnum::Reader, array $attributes = [], bool $withPerimeter = true): User
{
    $teamId = getPermissionsTeamId();

    return assignOrganisationRole(User::factory()->create($attributes), $role->value, is_string($teamId) ? $teamId : null, withPerimeter: $withPerimeter);
}

/**
 * @return array<string, mixed>
 */
function userPayload(array $overrides = []): array
{
    return [
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'email' => 'grace@example.com',
        'password' => 'correct-horse-battery',
        'roles' => [RoleEnum::Reader->value],
        'is_active' => true,
        ...$overrides,
    ];
}

it('denies a reader access to the user inventory and writes', function (): void {
    $reader = managedUser();
    $other = managedUser();

    $this->actingAs($reader)->get(route('users.index'))->assertForbidden();
    $this->getJson(route('users.index'))->assertForbidden();
    $this->getJson(route('users.assignable-roles'))->assertForbidden();
    $this->actingAs($reader)->post(route('users.store'), userPayload())->assertForbidden();
    $this->actingAs($reader)->put(route('users.update', $other), userPayload())->assertForbidden();
    $this->actingAs($reader)->delete(route('users.destroy', $other))->assertForbidden();
    $this->actingAs($reader)->post(route('users.password-reset', $other))->assertForbidden();
});

it('lists users for an admin', function (): void {
    $admin = managedUser(RoleEnum::Admin);
    managedUser();

    $this->actingAs($admin)->get(route('users.index'))
        ->assertInertia(fn (Assert $page) => $page->component('admin/users/index')
            ->has('users.data', 2)
            ->where('roles', fn ($roles) => collect($roles)->pluck('name')->all() === [RoleEnum::Admin->value, RoleEnum::Reader->value]));
});

it('paginates users only when Inertia requests them', function (): void {
    $admin = managedUser(RoleEnum::Admin);
    managedUser();

    $connection = DB::connection();
    $connection->enableQueryLog();
    try {
        $this->actingAs($admin)->get(route('users.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('users.data', 2)
                ->loadDeferredProps(fn (Assert $deferred) => $deferred
                    ->where('review.open_proposals', 0)
                    ->missing('users')
                    ->missing('roles')));
        $queries = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    $paginationCounts = array_filter($queries, fn (array $entry): bool => str_starts_with(
        str_replace(['"', '`'], '', $entry['query']),
        'select count(*) as aggregate from users ',
    ));
    expect($paginationCounts)->toHaveCount(1);
});

it('loads the role picker catalog once for the instance administrator', function (): void {
    $admin = grantInstanceSuperAdmin(User::factory()->create());
    User::factory()->count(3)->create();

    $connection = DB::connection();
    $connection->enableQueryLog();
    try {
        $this->actingAs($admin)->get(route('users.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('users.data', 4)
                ->where('users.data.0.can_update', true)
                ->has('roles'));
        $queries = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    $roleCatalogQueries = array_filter($queries, function (array $entry): bool {
        $sql = str_replace(['"', '`'], '', $entry['query']);

        return str_starts_with($sql, 'select * from roles') && str_contains($sql, 'order by name');
    });
    expect($roleCatalogQueries)->toHaveCount(1);
});

it('searches, sorts and paginates users', function (): void {
    $admin = managedUser(RoleEnum::Admin, ['first_name' => 'Zed', 'last_name' => 'Admin', 'email' => 'zed@example.com']);
    managedUser(attributes: ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com']);
    managedUser(attributes: ['first_name' => 'Alan', 'last_name' => 'Turing', 'email' => 'alan@example.com']);

    $this->actingAs($admin)->get(route('users.index', ['search' => 'ada@', 'sort' => 'name', 'direction' => 'asc']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('users.data', 1)
            ->where('users.data.0.name', 'Ada Lovelace')
            ->where('filters', ['search' => 'ada@', 'sort' => 'name', 'direction' => 'asc']));

    foreach (range(1, 8) as $index) {
        managedUser(attributes: ['first_name' => 'Zz', 'last_name' => "User {$index}"]);
    }

    $this->actingAs($admin)->get(route('users.index', ['sort' => 'name', 'direction' => 'asc', 'per_page' => 10]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('users.data', 10)
            ->where('users.data.0.name', 'Ada Lovelace')
            ->where('users.meta.per_page', 10)
            ->where('users.meta.last_page', 2));

    $this->actingAs($admin)->get(route('users.index', ['per_page' => 7]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('users.meta.per_page', 20));
});

it('creates an unverified user with roles and sends the mailbox verification link', function (): void {
    Notification::fake();
    $this->actingAs(managedUser(RoleEnum::Admin))
        ->post(route('users.store'), userPayload())
        ->assertRedirect(route('users.index'));

    $user = User::query()->where('email', 'grace@example.com')->sole();

    expect($user->hasRole(RoleEnum::Reader->value))->toBeTrue()
        ->and($user->hasVerifiedEmail())->toBeFalse()
        ->and($user->is_active)->toBeTrue();
    Notification::assertSentToTimes($user, VerifyEmail::class, 1);

    $this->post(route('users.password-reset', $user))->assertRedirect();
    Notification::assertNotSentTo($user, ResetPassword::class);
    $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
});

it('lets an existing unverified user sign in with an administrator-set password and verify their address', function (): void {
    Notification::fake();
    $user = managedUser(attributes: ['email_verified_at' => null]);
    $password = 'temporary-slate-bridge';

    $this->actingAs(managedUser(RoleEnum::Admin))
        ->put(route('users.update', $user), userPayload(['email' => $user->email, 'password' => $password]))
        ->assertRedirect(route('users.index'));
    expect($user->refresh()->hasVerifiedEmail())->toBeFalse();

    $this->post(route('logout'))->assertRedirect();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => $password])->assertRedirect();
    $this->assertAuthenticatedAs($user);
    $this->get(route('dashboard'))->assertRedirect(route('verification.notice'));
    $this->from(route('verification.notice'))->post(route('verification.send'))->assertRedirect(route('verification.notice'));

    $verification = Notification::sent($user, VerifyEmail::class)->sole();
    $this->get($verification->toMail($user)->actionUrl)->assertRedirect();
    expect($user->refresh()->hasVerifiedEmail())->toBeTrue();
});

it('validates new users', function (): void {
    $admin = managedUser(RoleEnum::Admin);

    $this->actingAs($admin)
        ->post(route('users.store'), userPayload(['email' => $admin->email, 'roles' => []]))
        ->assertSessionHasErrors(['email', 'roles']);
});

it('updates a user and keeps the password when empty', function (): void {
    $user = managedUser();
    $password = $user->password;

    $this->actingAs(managedUser(RoleEnum::Admin))
        ->put(route('users.update', $user), userPayload(['password' => '', 'roles' => [RoleEnum::Admin->value]]))
        ->assertRedirect(route('users.index'));

    $user->refresh();

    expect($user->name)->toBe('Grace Hopper')
        ->and($user->password)->toBe($password)
        ->and($user->getRoleNames()->all())->toBe([RoleEnum::Admin->value]);
});

it('asks the user to verify an email an admin changed', function (): void {
    Notification::fake();
    $user = managedUser();
    $previousEmail = $user->email;
    $previousPassword = $user->password;
    $this->actingAs(managedUser(RoleEnum::Admin));
    $update = fn (string $email) => $this
        ->put(route('users.update', $user), userPayload(['email' => $email, 'password' => '']))
        ->assertRedirect(route('users.index'));

    $update($previousEmail);

    expect($user->refresh()->hasVerifiedEmail())->toBeTrue();
    Notification::assertNothingSent();

    $update('grace@example.com');

    expect($user->refresh()->email)->toBe('grace@example.com')
        ->and($user->hasVerifiedEmail())->toBeFalse()
        ->and($user->password)->toBe($previousPassword);
    Notification::assertSentToTimes($user, VerifyEmail::class, 1);
    Notification::assertSentOnDemandOnce(AccountConfirmationChangedNotification::class);
    Notification::assertSentOnDemand(AccountConfirmationChangedNotification::class,
        static fn (AccountConfirmationChangedNotification $notification, array $channels, $notifiable): bool => $notifiable->routes['mail'] === $previousEmail
            && in_array(__('The email address on your Instituta account changed.'), $notification->toMail($notifiable)->introLines, true));
});

it('notifies the prior address when an administrator changes both email and password', function (bool $wasVerified): void {
    Notification::fake();
    $user = managedUser(attributes: ['email_verified_at' => $wasVerified ? now() : null]);
    $previousEmail = $user->email;

    $this->actingAs(managedUser(RoleEnum::Admin))
        ->put(route('users.update', $user), userPayload(['email' => 'grace@example.com']))
        ->assertRedirect(route('users.index'));

    Notification::assertSentOnDemand(AccountConfirmationChangedNotification::class,
        static fn ($notification, $channels, $notifiable): bool => $notifiable->routes['mail'] === $previousEmail);
    Notification::assertSentTo($user, VerifyEmail::class);
    expect($user->refresh()->hasVerifiedEmail())->toBeFalse();
})->with(['verified' => true, 'unverified' => false]);

it('deactivates a user, who can then not log in', function (): void {
    $user = managedUser();

    $this->actingAs(managedUser(RoleEnum::Admin))
        ->put(route('users.update', $user), userPayload(['email' => $user->email, 'password' => '', 'is_active' => false]))
        ->assertRedirect(route('users.index'));

    expect($user->fresh()->is_active)->toBeFalse();

    auth()->logout();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHasErrors('email');
    $this->assertGuest();
});

it('permanently revokes the deactivated person’s API keys and connected apps', function (): void {
    $user = managedUser();
    $admin = managedUser(RoleEnum::Admin);
    $person = $user->principals()->sole();
    $agent = Principal::factory()->agent()->create([
        'organisation_id' => $person->organisation_id,
        'owner_principal_id' => $person->id,
    ]);
    createBrainGrant(['principal_id' => $agent->id]);

    $issue = fn (Principal $owner): array => app(CreateApiKeyAction::class)->execute(
        principal: $owner,
        name: 'Test API key',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $owner->organisation_id,
        role: BrainRoleEnum::Member,
        maxVisibility: VisibilityEnum::Internal,
        createdBy: $user,
    );
    $ownedKeys = [$issue($person), $issue($agent)];
    $otherKey = $issue($admin->principals()->sole());
    $oauthGrant = ApiKey::factory()->create([
        'owner_principal_id' => $person->id,
        'created_by' => $user->id,
        'credential_kind' => CredentialKindEnum::OauthGrant->value,
        'oauth_client_id' => Str::uuid()->toString(),
    ]);
    DB::table('oauth_access_tokens')->insert([
        'id' => $oauthGrant->id, 'client_id' => $oauthGrant->oauth_client_id,
        'user_id' => $user->id, 'api_key_id' => $oauthGrant->id, 'revoked' => false,
    ]);
    DB::table('oauth_refresh_tokens')->insert([
        'id' => $oauthGrant->id, 'access_token_id' => $oauthGrant->id, 'revoked' => false,
    ]);
    $read = fn (array $issued) => $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$issued['plain']]);
    $update = fn (bool $isActive) => $this->actingAs($admin)
        ->put(route('users.update', $user), userPayload(['email' => $user->email, 'password' => '', 'is_active' => $isActive]))
        ->assertRedirect(route('users.index'));

    foreach ([...$ownedKeys, $otherKey] as $issued) {
        $read($issued)->assertOk();
    }

    $update(false);
    expect($user->fresh()->is_active)->toBeFalse()
        ->and($oauthGrant->fresh()->oauth_revocation_reason)->toBe('sessions_revoked')
        ->and($oauthGrant->fresh()->revoked_by)->toBe($admin->id);
    foreach ($ownedKeys as $issued) {
        $read($issued)->assertUnauthorized();
        expect($issued['key']->fresh()->revoked_at)->not->toBeNull()
            ->and($issued['key']->fresh()->revocation_reason)->toBe('admin')
            ->and($issued['key']->fresh()->revoked_by)->toBe($admin->id);
        $entry = Activity::query()->where('log_name', 'api-keys')->where('event', 'revoked')->where('subject_id', $issued['key']->id)->sole();
        expect($entry->properties->get('name'))->toBe($issued['key']->name)
            ->and($entry->properties->get('reason'))->toBe('account_deactivated')
            ->and($entry->causer?->is($admin))->toBeTrue();
    }
    $read($otherKey)->assertOk();

    $update(true);
    expect($user->fresh()->is_active)->toBeTrue()
        ->and($oauthGrant->fresh()->revoked_at)->not->toBeNull()
        ->and((bool) DB::table('oauth_access_tokens')->where('id', $oauthGrant->id)->value('revoked'))->toBeTrue()
        ->and((bool) DB::table('oauth_refresh_tokens')->where('id', $oauthGrant->id)->value('revoked'))->toBeTrue();
    foreach ($ownedKeys as $issued) {
        $read($issued)->assertUnauthorized();
        expect($issued['key']->fresh()->revoked_at)->not->toBeNull();
    }
    $read($otherKey)->assertOk();
    $read($issue($person))->assertOk();
    $read($issue($agent))->assertOk();
});

it('revokes credentials left on a previously deactivated account before reactivating it', function (): void {
    $user = managedUser(attributes: ['is_active' => false]);
    $person = $user->principals()->sole();
    $key = ApiKey::factory()->create(['owner_principal_id' => $person->id]);
    $oauthGrant = ApiKey::factory()->create([
        'owner_principal_id' => $person->id,
        'created_by' => $user->id,
        'credential_kind' => CredentialKindEnum::OauthGrant->value,
        'oauth_client_id' => Str::uuid()->toString(),
    ]);

    $admin = managedUser(RoleEnum::Admin);
    $this->actingAs($admin)
        ->put(route('users.update', $user), userPayload(['email' => $user->email, 'password' => '']))
        ->assertRedirect(route('users.index'));

    expect($user->fresh()->is_active)->toBeTrue()
        ->and($key->fresh()->revoked_at)->not->toBeNull()
        ->and($oauthGrant->fresh()->revoked_at)->not->toBeNull()
        ->and($oauthGrant->fresh()->revoked_by)->toBe($admin->id);
});

it('keeps an account inactive when connected app revocation cannot finish', function (): void {
    $user = managedUser(attributes: ['is_active' => false]);
    $admin = managedUser(RoleEnum::Admin);
    $grant = ApiKey::factory()->create([
        'owner_principal_id' => $user->principals()->sole()->id,
        'created_by' => $user->id,
        'credential_kind' => CredentialKindEnum::OauthGrant->value,
        'oauth_client_id' => Str::uuid()->toString(),
    ]);
    $originalStore = app(GrantStoreContract::class);
    $store = Mockery::mock(AccountGrantStoreContract::class);
    $store->shouldReceive('activeAcrossOrganisationsForUser')->once()->andThrow(new RuntimeException('Store temporarily unavailable'));
    $this->app->instance(GrantStoreContract::class, $store);
    Bus::fake([RetryAccountMcpOAuthRevocationJob::class])->serializeAndRestore();

    $this->actingAs($admin)
        ->put(route('users.update', $user), userPayload(['email' => $user->email, 'password' => '']))
        ->assertSessionHasErrors('is_active');

    expect($user->fresh()->is_active)->toBeFalse();
    $retry = Bus::dispatched(RetryAccountMcpOAuthRevocationJob::class)->sole();
    expect($retry->userId)->toBe($user->id)
        ->and($retry->shouldOnlyRevokeInactiveAccount)->toBeTrue();

    $this->app->instance(GrantStoreContract::class, $originalStore);
    auth()->logout();
    $retry->handle(app(RevokeUserOAuthGrantsAction::class));
    expect($grant->fresh()->revoked_by)->toBe($admin->id);
});

it('reactivates an account without active apps without starting an OAuth sweep', function (): void {
    $user = managedUser(attributes: ['is_active' => false]);
    $store = Mockery::mock(AccountGrantStoreContract::class);
    $store->shouldReceive('activeAcrossOrganisationsForUser')->never();
    $this->app->instance(GrantStoreContract::class, $store);

    $this->actingAs(managedUser(RoleEnum::Admin))
        ->put(route('users.update', $user), userPayload(['email' => $user->email, 'password' => '']))
        ->assertRedirect(route('users.index'));

    expect($user->fresh()->is_active)->toBeTrue();
});

it('revokes browser sessions when an administrator changes account credentials', function (bool $isActive, string $password): void {
    config(['session.driver' => 'database']);
    $user = managedUser(attributes: ['remember_token' => 'old-remember-token']);
    DB::table('sessions')->insert([
        'id' => 'target-browser', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time(),
    ]);

    $this->actingAs(managedUser(RoleEnum::Admin))->put(route('users.update', $user), userPayload([
        'email' => $user->email, 'is_active' => $isActive, 'password' => $password,
    ]))->assertRedirect(route('users.index'));

    $this->assertDatabaseMissing('sessions', ['id' => 'target-browser']);
    expect($user->refresh()->remember_token)->not->toBe('old-remember-token');
})->with(['deactivation' => [false, ''], 'password replacement' => [true, 'correct-horse-battery']]);

it('ends personal key and connected-app access when an administrator sets a password', function (): void {
    $user = managedUser();
    $administrator = managedUser(RoleEnum::Admin);
    $person = $user->principals()->sole();
    $key = ApiKey::factory()->create(['owner_principal_id' => $person->id]);
    $grant = ApiKey::factory()->create([
        'owner_principal_id' => $person->id,
        'created_by' => $user->id,
        'credential_kind' => CredentialKindEnum::OauthGrant->value,
        'oauth_client_id' => Str::uuid()->toString(),
    ]);
    DB::table('oauth_access_tokens')->insert([
        'id' => $grant->id, 'client_id' => $grant->oauth_client_id,
        'user_id' => $user->id, 'api_key_id' => $grant->id, 'revoked' => false,
    ]);
    DB::table('oauth_refresh_tokens')->insert([
        'id' => $grant->id, 'access_token_id' => $grant->id, 'revoked' => false,
    ]);

    $this->actingAs($administrator)
        ->put(route('users.update', $user), userPayload(['email' => $user->email]))
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    expect($grant->fresh()->oauth_revocation_reason)->toBe('sessions_revoked')
        ->and($grant->fresh()->revoked_by)->toBe($administrator->id)
        ->and($key->fresh()->revocation_reason)->toBe('security')
        ->and($key->fresh()->revoked_by)->toBe($administrator->id)
        ->and($key->fresh()->revoked_at)->not->toBeNull();
    $entry = Activity::query()->where('log_name', 'api-keys')->where('event', 'revoked')->where('subject_id', $key->id)->sole();
    expect($entry->properties->get('reason'))->toBe('account_recovered')
        ->and((string) $entry->causer_id)->toBe((string) $administrator->id);
    $this->assertDatabaseHas('oauth_access_tokens', ['id' => $grant->id, 'revoked' => true]);
    $this->assertDatabaseHas('oauth_refresh_tokens', ['id' => $grant->id, 'revoked' => true]);
});

it('deletes a user and preserves the administrator on the revoked keys', function (): void {
    $user = managedUser();
    $administrator = managedUser(RoleEnum::Admin);
    $key = ApiKey::factory()->create(['owner_principal_id' => $user->principals()->sole()->id]);

    $this->actingAs($administrator)
        ->delete(route('users.destroy', $user))
        ->assertRedirect(route('users.index'));

    expect(User::query()->whereKey($user->id)->exists())->toBeFalse()
        ->and($key->refresh()->revoked_at)->not->toBeNull()
        ->and($key->revocation_reason)->toBe('admin')
        ->and($key->revoked_by)->toBe($administrator->id);
});

it('blocks deleting or deactivating yourself', function (): void {
    $admin = managedUser(RoleEnum::Admin);

    $this->actingAs($admin)->delete(route('users.destroy', $admin))->assertForbidden();
    $this->actingAs($admin)
        ->put(route('users.update', $admin), userPayload(['email' => $admin->email, 'roles' => [RoleEnum::Admin->value], 'is_active' => false]))
        ->assertSessionHasErrors('is_active');

    expect($admin->fresh()->is_active)->toBeTrue();
});

it('protects the last super-admin', function (): void {
    $organisation = Organisation::factory()->create();
    $superAdmin = grantInstanceSuperAdmin(User::factory()->create());
    app(GrantOrganisationAccessAction::class)->execute($superAdmin, $organisation, BrainRoleEnum::Owner);

    $inactive = grantInstanceSuperAdmin(User::factory()->create(['is_active' => false]));
    app(GrantOrganisationAccessAction::class)->execute($inactive, $organisation, BrainRoleEnum::Member);

    $this->actingAs($superAdmin)
        ->put(route('users.update', $superAdmin), userPayload(['email' => $superAdmin->email, 'roles' => [RoleEnum::Admin->value]]))
        ->assertSessionHasErrors('roles');

    expect(app(EffectivePermissionResolverService::class)->isSuperAdmin($superAdmin->fresh()))->toBeTrue();

    $second = grantInstanceSuperAdmin(User::factory()->create());
    app(GrantOrganisationAccessAction::class)->execute($second, $organisation, BrainRoleEnum::Owner);

    $this->actingAs($second)
        ->put(route('users.update', $superAdmin), userPayload(['email' => $superAdmin->email, 'roles' => [RoleEnum::Admin->value]]))
        ->assertSessionHasNoErrors();

    expect(app(EffectivePermissionResolverService::class)->isSuperAdmin($superAdmin->fresh()))->toBeFalse();

    $this->actingAs($second)->delete(route('users.destroy', $second))->assertForbidden();
});

it('shows a roles error until existing organisation roles are removed before promotion', function (): void {
    $superAdmin = grantInstanceSuperAdmin(User::factory()->create());
    $user = managedUser();
    $payload = userPayload(['email' => $user->email, 'password' => '']);

    $this->actingAs($superAdmin)->from(route('users.index'))
        ->put(route('users.update', $user), [...$payload, 'roles' => [RoleEnum::SuperAdmin->value]])
        ->assertRedirect(route('users.index'))
        ->assertSessionHasErrors(['roles' => 'Remove this user’s organisation roles and any group memberships that grant them before assigning super-admin.']);

    $this->assertDatabaseHas('model_has_roles', [
        'model_id' => $user->id,
        'model_type' => $user->getMorphClass(),
        'role_id' => Role::findByName(RoleEnum::Reader->value)->id,
    ]);

    expect($user->fresh()->first_name)->toBe($user->first_name)
        ->and(app(EffectivePermissionResolverService::class)->isSuperAdmin($user->fresh()))->toBeFalse();

    $this->put(route('users.update', $user), [...$payload, 'roles' => []])
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    $this->put(route('users.update', $user), [...$payload, 'roles' => [RoleEnum::SuperAdmin->value]])
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    expect(app(EffectivePermissionResolverService::class)->isSuperAdmin($user->fresh()))->toBeTrue();
});

it('refuses super-admin and an organisation role submitted together', function (): void {
    $superAdmin = grantInstanceSuperAdmin(User::factory()->create());
    $user = User::factory()->create();

    $this->actingAs($superAdmin)->from(route('users.index'))
        ->put(route('users.update', $user), userPayload([
            'email' => $user->email,
            'password' => '',
            'roles' => [RoleEnum::SuperAdmin->value, RoleEnum::Reader->value],
        ]))
        ->assertRedirect(route('users.index'))
        ->assertSessionHasErrors(['roles' => 'Select super-admin on its own.']);

    expect(app(EffectivePermissionResolverService::class)->isSuperAdmin($user->fresh()))->toBeFalse();
});

it('shows a groups error when promoting a user with a role-granting group selected', function (): void {
    $organisation = Organisation::factory()->create();
    $superAdmin = grantInstanceSuperAdmin(User::factory()->create());
    $user = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($superAdmin, $organisation, BrainRoleEnum::Owner);
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, BrainRoleEnum::Member);
    $group = UserGroup::factory()->create(['organisation_id' => $organisation->id]);
    $reader = Role::findByName(RoleEnum::Reader->value);
    writeGroupFixture($group, fn ($write) => $write->syncRoles($group, [$reader->id], isProvisioning: true));

    $this->actingAs($superAdmin)->from(route('users.index'))
        ->put(route('users.update', $user), userPayload([
            'email' => $user->email,
            'password' => '',
            'roles' => [RoleEnum::SuperAdmin->value],
            'group_ids' => [$group->public_id],
        ]))
        ->assertRedirect(route('users.index'))
        ->assertSessionHasErrors(['group_ids' => 'Deselect groups that grant organisation roles before assigning super-admin.']);

    expect($user->fresh()->first_name)->toBe($user->first_name)
        ->and($user->groups()->exists())->toBeFalse()
        ->and(app(EffectivePermissionResolverService::class)->isSuperAdmin($user->fresh()))->toBeFalse();
});

it('lets only a super-admin manage super-admins', function (): void {
    $admin = managedUser(RoleEnum::Admin);
    $superAdmin = managedUser(RoleEnum::SuperAdmin);
    $reader = managedUser();

    $this->actingAs($admin)
        ->put(route('users.update', $superAdmin), userPayload(['email' => $superAdmin->email, 'roles' => [RoleEnum::Admin->value]]))
        ->assertForbidden();
    $this->actingAs($admin)->delete(route('users.destroy', $superAdmin))->assertForbidden();
    $this->actingAs($admin)
        ->put(route('users.update', $reader), userPayload(['email' => $reader->email, 'roles' => [RoleEnum::SuperAdmin->value]]))
        ->assertSessionHasErrors('roles.0');
    $this->actingAs($admin)
        ->put(route('users.update', $admin), userPayload(['email' => $admin->email, 'roles' => [RoleEnum::SuperAdmin->value]]))
        ->assertSessionHasErrors('roles.0');

    expect($reader->fresh()->hasRole(RoleEnum::SuperAdmin->value))->toBeFalse();
});

it('sends a password-reset email through Fortify', function (): void {
    Notification::fake();
    $user = managedUser();

    $this->actingAs(managedUser(RoleEnum::Admin))
        ->post(route('users.password-reset', $user))
        ->assertRedirect();

    Notification::assertSentTo($user, ResetPassword::class);
});

it('splits user permissions per operation', function (): void {
    Role::query()->create(['name' => 'user-viewer', 'guard_name' => 'web', 'organisation_id' => null])
        ->givePermissionTo(PermissionEnum::CanShowUsers->value);

    // Editor holds every permission of `limited-reader`, so RoleGrantService lets them touch it.
    Role::query()->create(['name' => 'user-editor', 'guard_name' => 'web', 'organisation_id' => null])
        ->givePermissionTo([
            PermissionEnum::CanShowUsers->value,
            PermissionEnum::CanEditUsers->value,
        ]);

    Role::query()->create(['name' => 'limited-reader', 'guard_name' => 'web', 'organisation_id' => null])
        ->givePermissionTo(PermissionEnum::CanShowUsers->value);

    $organisationId = permissionsOrganisation();
    $viewer = assignOrganisationRole(User::factory()->create(), 'user-viewer', $organisationId);
    $editor = assignOrganisationRole(User::factory()->create(), 'user-editor', $organisationId);
    $target = assignOrganisationRole(User::factory()->create(), 'limited-reader', $organisationId);

    $this->actingAs($viewer)->get(route('users.index'))->assertOk();
    $this->actingAs($viewer)->post(route('users.store'), userPayload())->assertForbidden();
    $this->actingAs($viewer)->put(route('users.update', $target), userPayload(['email' => $target->email]))->assertForbidden();

    $this->actingAs($editor)->post(route('users.store'), userPayload())->assertForbidden();
    $this->actingAs($editor)->delete(route('users.destroy', $target))->assertForbidden();
    $this->actingAs($editor)
        ->put(route('users.update', $target), userPayload([
            'email' => $target->email,
            'password' => '',
            'roles' => ['limited-reader'],
        ]))
        ->assertRedirect(route('users.index'));

    expect($target->fresh()->first_name)->toBe('Grace');
});

it('lists the roles the user may grant for the role picker', function (): void {
    $admin = managedUser(RoleEnum::Admin);

    $this->actingAs($admin)->getJson(route('users.assignable-roles'))
        ->assertOk()
        ->assertJsonPath('last_page', 1)
        ->assertJson(fn ($json) => $json->has('data')->etc());

    $names = collect($this->actingAs($admin)->getJson(route('users.assignable-roles'))->json('data'))->pluck('name');
    expect($names)->not->toContain(RoleEnum::SuperAdmin->value)
        ->and(collect($this->actingAs($admin)->getJson(route('users.assignable-roles', ['search' => 'read']))->json('data'))->pluck('name')->all())
        ->toBe([RoleEnum::Reader->value]);

    $this->actingAs(User::factory()->create())->getJson(route('users.assignable-roles'))->assertForbidden();
});

it('checks the organisation role when a global role with the same name is grantable', function (): void {
    $organisationId = permissionsOrganisation();
    Role::query()->create(['name' => 'delegated-editor', 'guard_name' => 'web', 'organisation_id' => null])
        ->givePermissionTo([PermissionEnum::CanShowUsers->value, PermissionEnum::CanEditUsers->value]);
    Role::query()->create(['name' => 'scoped-reader', 'guard_name' => 'web', 'organisation_id' => null])
        ->givePermissionTo(PermissionEnum::CanShowUsers->value);
    $scopedRole = Role::query()->create(['name' => 'scoped-reader', 'guard_name' => 'web', 'organisation_id' => $organisationId]);
    $scopedRole->givePermissionTo(PermissionEnum::CanDeleteUsers->value);

    $editor = assignOrganisationRole(User::factory()->create(), 'delegated-editor', $organisationId);
    $target = assignOrganisationRole(User::factory()->create(), $scopedRole, $organisationId);

    $this->actingAs($editor)->getJson(route('users.assignable-roles', ['search' => 'scoped-reader']))
        ->assertOk()->assertJsonCount(0, 'data');
    $this->put(route('users.update', $target), userPayload(['email' => $target->email, 'roles' => ['scoped-reader']]))
        ->assertForbidden();
});

it('makes a user created by an admin a member of the admin organisation', function (): void {
    $organisation = Organisation::factory()->create();
    $admin = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin, $organisation->id);

    $this->actingAs($admin)->post(route('users.store'), userPayload())->assertRedirect(route('users.index'));

    $created = User::query()->where('email', 'grace@example.com')->firstOrFail();
    $grant = brainGrantsFor($created->principals()->sole())->sole();

    expect($grant->scopeId)->toBe($organisation->id)
        ->and($grant->role)->toBe(BrainRoleEnum::Member);
});

it('creates a user without a perimeter when the admin has none', function (): void {
    // Instance super-admin has no organisation perimeter; CreateUser must not invent one.
    // Org-scoped roles need an organisation_id, so this path creates an instance super-admin only.
    $admin = grantInstanceSuperAdmin(User::factory()->create());

    $this->actingAs($admin)
        ->post(route('users.store'), userPayload(['roles' => [RoleEnum::SuperAdmin->value]]))
        ->assertRedirect(route('users.index'));

    expect(User::query()->where('email', 'grace@example.com')->firstOrFail()->principals()->count())->toBe(0);
});

it('includes groups on the users index payload and keeps username on save', function (): void {
    $organisation = Organisation::factory()->create();
    $admin = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin, $organisation->id);
    $group = UserGroup::factory()->create([
        'organisation_id' => $organisation->id,
        'name' => 'Editors',
    ]);
    $member = assignOrganisationRole(User::factory()->create([
        'username' => 'member.one',
        'first_name' => 'Member',
        'last_name' => 'One',
        'email' => 'member.one@example.com',
    ]), RoleEnum::Reader, $organisation->id);

    $this->actingAs($admin)
        ->put(route('users.update', $member), [
            'first_name' => 'Member',
            'last_name' => 'One',
            'username' => 'member.one',
            'email' => 'member.one@example.com',
            'roles' => [RoleEnum::Reader->value],
            'is_active' => true,
            'group_ids' => [$group->public_id],
        ])
        ->assertRedirect(route('users.index'));

    $this->actingAs($admin)
        ->get(route('users.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/users/index')
            ->where('users.data', function ($rows) use ($member): bool {
                $row = collect($rows)->firstWhere('email', $member->email);

                return is_array($row)
                    && ($row['username'] ?? null) === 'member.one'
                    && collect($row['groups'] ?? [])->contains(fn ($groupRow) => ($groupRow['name'] ?? null) === 'Editors');
            }));

    $this->actingAs($admin)
        ->put(route('users.update', $member), [
            'first_name' => 'Member',
            'last_name' => 'One',
            'username' => 'member.renamed',
            'email' => 'member.one@example.com',
            'roles' => [RoleEnum::Reader->value],
            'is_active' => true,
            'group_ids' => [$group->public_id],
        ])
        ->assertRedirect(route('users.index'));

    expect($member->fresh()->username)->toBe('member.renamed')
        ->and($member->fresh()->groups()->pluck('user_groups.id')->all())->toBe([$group->id]);
});
