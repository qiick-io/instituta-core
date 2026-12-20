<?php

declare(strict_types=1);

use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\GitCredentialKindEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Enums\SourceProviderEnum;
use App\Enums\SyncStatusEnum;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\GitCredential;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Source;
use App\Models\User;
use App\Notifications\GitCredentialExpiringNotification;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\GitCredentialsService;
use App\Services\ResolveGitAuthService;
use App\Services\SourceSyncScheduleService;
use App\Services\SourceSyncService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

/**
 * @return array{organisation: Organisation, user: User, principal: Principal}
 */
function gitCredentialsAdmin(): array
{
    $organisation = Organisation::factory()->create();
    $user = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin, $organisation->id);
    $principal = $user->principals()->where('organisation_id', $organisation->id)->firstOrFail();
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'role' => BrainRoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    return compact('organisation', 'user', 'principal');
}

it('encrypts the secret at rest and never returns it in the UI payload', function (): void {
    $seed = gitCredentialsAdmin();

    $this->actingAs($seed['user'])->post(route('integrations.git-credentials.store'), [
        'name' => 'Acme GitHub',
        'host' => 'github.com',
        'kind' => 'github_fine_grained',
        'secret' => 'ghs_super-secret-token-value',
        'expires_at' => now()->addMonth()->toDateString(),
    ])->assertRedirect(route('repositories.index', ['tab' => 'connections']));

    $credential = GitCredential::query()->sole();
    $raw = DB::table('source_connections')->where('id', $credential->id)->value('access_token_ciphertext');

    expect($raw)->not->toBe('ghs_super-secret-token-value')
        ->and($credential->secret)->toBe('ghs_super-secret-token-value')
        ->and($credential->secret_hint)->toBe('alue');

    $this->actingAs($seed['user'])->get(route('repositories.index', ['tab' => 'connections']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('brain/sources')
            ->where('activeTab', 'connections')
            ->where('canManageGitCredentials', true)
            ->has('connections', 1)
            ->where('connections.0.secret_hint', 'alue')
            ->missing('connections.0.secret'));
});

it('hands off the tested repository URL and credential ID without adding the source', function (): void {
    $seed = gitCredentialsAdmin();
    $remoteUrl = 'https://github.com/example/knowledge';

    $this->actingAs($seed['user'])->post(route('integrations.git-credentials.store'), [
        'name' => 'Knowledge',
        'host' => 'github.com',
        'kind' => 'github_fine_grained',
        'secret' => 'draft-credential-secret',
        'expires_at' => now()->addMonth()->toDateString(),
        'source_remote_url' => $remoteUrl,
    ])->assertRedirect(route('repositories.index'));

    $credential = GitCredential::query()->sole();
    $this->get(route('repositories.index'))->assertInertia(fn ($page) => $page
        ->hasFlash('sourceDraft', ['remoteUrl' => $remoteUrl, 'gitCredentialId' => $credential->id, 'provider' => 'github'])
        ->has('sources', 0));
});

it('moves connections out of Instance Integrations and redirects the old links', function (): void {
    $seed = gitCredentialsAdmin();
    GitCredential::factory()->create([
        'organisation_id' => $seed['organisation']->id,
        'host' => 'github.com',
        'name' => 'Knowledge connection',
        'secret' => 'instance-page-secret',
    ]);

    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()))
        ->get(route('instance.integrations.edit'))
        ->assertInertia(fn ($page) => $page
            ->component('settings/integrations')
            ->has('mcpOAuth')
            ->missing('credentials'));

    $this->actingAs($seed['user'])->get(route('integrations.index'))->assertRedirect(route('repositories.index', ['tab' => 'connections']));
    $this->get('/settings/integrations/git-credentials')->assertRedirect(route('repositories.index', ['tab' => 'connections']));
    $this->get('/settings/repositories?new=1')->assertRedirect(route('repositories.index', ['new' => 1]));
    $this->get(route('repositories.index', ['tab' => 'connections']))
        ->assertInertia(fn ($page) => $page
            ->where('connections.0.name', 'Knowledge connection')
            ->missing('connections.0.secret'));
});

it('refuses to assign a credential from another organisation', function (): void {
    $seed = gitCredentialsAdmin();
    $organisationB = Organisation::factory()->create();

    $foreign = GitCredential::factory()->create([
        'organisation_id' => $organisationB->id,
        'host' => 'github.com',
        'created_by' => $seed['user']->id,
    ]);

    $this->actingAs($seed['user'])->post(route('repositories.store'), [
        'name' => 'Brain',
        'provider' => SourceProviderEnum::Github->value,
        'remote_url' => 'https://github.com/acme/brain',
        'ref' => 'main',
        'adapter' => 'instituta',
        'default_visibility' => 'internal',
        'is_shared' => false,
        'git_credential_id' => $foreign->id,
        // Binding a credential needs an identity confirmation, which a foreign credential is never offered.
    ])->assertForbidden();

    expect(Source::query()->count())->toBe(0);
});

it('fails sync when the linked credential is expired and keeps the secret out of argv', function (): void {
    $organisation = Organisation::factory()->create();
    $credential = GitCredential::factory()->expired()->create([
        'organisation_id' => $organisation->id,
        'secret' => 'expired-secret-token',
        'secret_hint' => 'oken',
    ]);
    $source = Source::factory()->github()->create([
        'organisation_id' => $organisation->id,
        'remote_url' => 'https://github.com/acme/brain.git',
        'connection_id' => $credential->id,
    ]);

    Process::fake();

    $report = app(SourceSyncService::class)->sync($source);

    expect($report['message'])->toContain('expired')
        ->and($report['message'])->not->toContain('expired-secret-token');

    Process::assertNothingRan();
});

it('authenticates Git ciphertext against the tenant, row and credential slot', function (bool $isSameTenant, string $field): void {
    $original = GitCredential::factory()->create();
    $target = GitCredential::factory()->create([
        'organisation_id' => $isSameTenant ? $original->organisation_id : Organisation::factory(),
        'kind' => GitCredentialKindEnum::UsernameToken,
        'username' => 'fixture-user',
    ]);
    $source = Source::factory()->github()->for($target->organisation)->create(['connection_id' => $target->id]);
    $ciphertext = DB::table('source_connections')
        ->where('id', $field === 'access_token_ciphertext' ? $original->id : $target->id)
        ->value('access_token_ciphertext');
    DB::table('source_connections')->where('id', $target->id)->update([$field => $ciphertext]);

    expect(fn () => app(ResolveGitAuthService::class)->forSource($source, 'github.com'))
        ->toThrow(RuntimeException::class, 'could not be authenticated');
})->with([
    'same tenant, different row' => [true, 'access_token_ciphertext'],
    'different tenant and row' => [false, 'access_token_ciphertext'],
    'different field' => [true, 'auth_options_ciphertext'],
]);

it('passes GitHub auth through child-process env without the secret on argv', function (): void {
    config(['instituta.ingest.git_max_mib' => 1]);
    $organisation = Organisation::factory()->create();
    $credential = GitCredential::factory()->create([
        'organisation_id' => $organisation->id,
        'secret' => 'live-secret-token',
        'secret_hint' => 'oken',
        'expires_at' => now()->addMonth(),
    ]);
    $source = Source::factory()->github()->create([
        'organisation_id' => $organisation->id,
        'remote_url' => 'https://github.com/acme/brain.git',
        'connection_id' => $credential->id,
    ]);

    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('github.com')->once()->andReturn(['8.8.8.8']);
    $this->app->instance(HostResolverContract::class, $resolver);
    $this->app->forgetInstance(RemoteUrlGuard::class);

    Process::fake(function (PendingProcess $process) {
        if (in_array('help', (array) $process->command, true)) {
            return Process::result(output: "http.curloptResolve\n");
        }

        return Process::result(errorOutput: 'denied', exitCode: 1);
    });

    $report = app(SourceSyncService::class)->sync($source);

    expect($report['message'])->not->toContain('live-secret-token');

    Process::assertRan(function (PendingProcess $process): bool {
        $arguments = implode(' ', (array) $process->command);

        return in_array('ls-remote', (array) $process->command, true)
            && ! str_contains($arguments, 'live-secret-token')
            && ($process->environment['INSTITUTA_GIT_ASKPASS_PASSWORD'] ?? null) === 'live-secret-token'
            && isset($process->environment['GIT_ASKPASS']);
    });
})->group('connector-runtime-github');

it('notifies admins fourteen days and one day before credential expiry', function (): void {
    Notification::fake();

    $seed = gitCredentialsAdmin();
    $reader = assignOrganisationRole(User::factory()->create(), RoleEnum::Reader, $seed['organisation']->id);

    expect(app(EffectivePermissionResolverService::class)
        ->hasPermission($seed['user'], PermissionEnum::CanManageGitCredentials->value))->toBeTrue();

    GitCredential::factory()->create([
        'organisation_id' => $seed['organisation']->id,
        'expires_at' => now()->addDays(14)->addHours(12),
        'created_by' => $seed['user']->id,
    ]);

    $this->artisan('instituta:notify-expiring-git-credentials')->assertSuccessful();

    Notification::assertSentTo($seed['user'], GitCredentialExpiringNotification::class, function (GitCredentialExpiringNotification $notification): bool {
        return $notification->daysRemaining === 14;
    });
    Notification::assertNotSentTo($reader, GitCredentialExpiringNotification::class);

    GitCredential::query()->sole()->forceFill(['expires_at' => now()->addDays(1)->addHours(12)])->save();
    $this->artisan('instituta:notify-expiring-git-credentials')->assertSuccessful();
    Notification::assertSentTo(
        $seed['user'],
        GitCredentialExpiringNotification::class,
        fn (GitCredentialExpiringNotification $notification): bool => $notification->daysRemaining === 1,
    );
});

it('pluralizes the git credential expiry mail subject in every locale', function (): void {
    $seed = gitCredentialsAdmin();
    Notification::fake();
    GitCredential::factory()->create([
        'organisation_id' => $seed['organisation']->id,
        'expires_at' => now()->addDays(1)->addHours(12),
        'created_by' => $seed['user']->id,
    ]);

    $this->artisan('instituta:notify-expiring-git-credentials')->assertSuccessful();

    $notification = Notification::sent($seed['user'], GitCredentialExpiringNotification::class)->sole();
    $subjects = collect(['en', 'de', 'it'])->mapWithKeys(function (string $locale) use ($notification, $seed): array {
        app()->setLocale($locale);

        return [$locale => $notification->toMail($seed['user'])->subject];
    });

    expect($subjects->all())->toBe([
        'en' => 'Git credential expires in 1 day',
        'de' => 'Git-Zugangsdaten laufen in 1 Tag ab',
        'it' => 'La credenziale Git scade tra 1 giorno',
    ]);
});

it('forbids readers from managing git credentials', function (): void {
    $organisation = Organisation::factory()->create();
    $reader = assignOrganisationRole(User::factory()->create(), RoleEnum::Reader, $organisation->id);

    $this->actingAs($reader)->get(route('integrations.index'))->assertForbidden();
});

it('updates metadata without replacing the secret unless a new one is typed', function (): void {
    $seed = gitCredentialsAdmin();
    $credential = GitCredential::factory()->create([
        'organisation_id' => $seed['organisation']->id,
        'name' => 'Old name',
        'secret' => 'original-secret-token',
        'secret_hint' => 'oken',
        'created_by' => $seed['user']->id,
        'expires_at' => now()->addMonth(),
    ]);

    $this->actingAs($seed['user'])->put(route('integrations.git-credentials.update', $credential), [
        'name' => 'Renamed credential',
        'host' => 'github.com',
        'kind' => 'github_fine_grained',
        'expires_at' => now()->addMonths(2)->toDateString(),
    ])->assertRedirect(route('repositories.index', ['tab' => 'connections']));

    $credential->refresh();

    expect($credential->name)->toBe('Renamed credential')
        ->and($credential->secret)->toBe('original-secret-token')
        ->and($credential->secret_hint)->toBe('oken');

    $this->actingAs($seed['user'])->put(route('integrations.git-credentials.update', $credential), [
        'name' => 'Renamed credential',
        'host' => 'github.com',
        'kind' => 'github_fine_grained',
        'secret' => 'replacement-secret-token',
        'expires_at' => now()->addMonths(2)->toDateString(),
    ])->assertRedirect(route('repositories.index', ['tab' => 'connections']));

    $credential->refresh();

    expect($credential->secret)->toBe('replacement-secret-token')
        ->and($credential->secret_hint)->toBe('oken');
});

it('revokes a credential, hides and pauses its source, and refuses anonymous fallback', function (SourceProviderEnum $provider, string $host): void {
    config(['instituta.ingest.git_allowed_hosts' => $host.':443']);
    $seed = gitCredentialsAdmin();
    $credential = GitCredential::factory()->create([
        'organisation_id' => $seed['organisation']->id,
        'host' => $host,
        'kind' => GitCredentialKindEnum::HttpsToken,
        'secret' => 'revoke-me-secret-token',
        'created_by' => $seed['user']->id,
    ]);
    $source = Source::factory()->github()->create([
        'organisation_id' => $seed['organisation']->id,
        'provider' => $provider,
        'remote_url' => "https://{$host}/example/brain",
        'connection_id' => $credential->id,
        'access_mode' => 'connection',
        'content_state' => 'visible',
        'sync_interval_minutes' => 15,
    ]);
    $item = Item::factory()->for($source)->create();
    $perimeterCandidates = DB::table('brain_items_candidates')->where('record_id', $item->id);
    $perimeterRows = DB::table('brain_scoped_items')->where('id', $item->id);
    expect($perimeterCandidates->exists())->toBeTrue()->and($perimeterRows->exists())->toBeTrue();
    expect(app(ResolveGitAuthService::class)->forSource($source, $host)?->password)->toBe('revoke-me-secret-token');

    $this->actingAs($seed['user'])
        ->delete(route('integrations.git-credentials.destroy', $credential))
        ->assertRedirect(route('repositories.index', ['tab' => 'connections']));

    expect(GitCredential::query()->find($credential->id))->toBeNull()
        ->and($source->fresh()->connection_id)->toBeNull();
    Process::fake();
    $report = app(SourceSyncService::class)->sync($source->refresh());
    expect($report['message'])->toContain('reconnect this source');
    Process::assertNothingRan();
    expect($perimeterCandidates->exists())->toBeFalse()
        ->and($perimeterRows->exists())->toBeFalse()
        ->and(app(SourceSyncScheduleService::class)->dueSources(now())->contains($source))->toBeFalse();

    $this->assertDatabaseHas('activity_log', [
        'log_name' => 'git-credentials',
        'description' => 'Git credential revoked',
    ]);

    $properties = DB::table('activity_log')
        ->where('log_name', 'git-credentials')
        ->where('description', 'Git credential revoked')
        ->value('properties');

    expect((string) $properties)->not->toContain('revoke-me-secret-token');
})->with([
    'git' => [SourceProviderEnum::Git, 'gitlab.com'],
    'github' => [SourceProviderEnum::Github, 'github.com'],
])->group('connector-runtime-git', 'connector-runtime-github');

it('authenticates the credential host and shows a corrupt connection as unusable', function (): void {
    $seed = gitCredentialsAdmin();
    $organisation = $seed['organisation'];
    $host = 'gitlab.com';
    config(['instituta.ingest.git_allowed_hosts' => $host.':443']);
    $credential = GitCredential::factory()->for($organisation)->create([
        'name' => 'Changed host',
        'kind' => GitCredentialKindEnum::UsernameToken,
        'username' => 'fixture-user',
    ]);
    $healthy = GitCredential::factory()->for($organisation)->create(['name' => 'Working connection']);
    $source = Source::factory()->github()->for($organisation)->create([
        'provider' => SourceProviderEnum::Git,
        'remote_url' => "https://{$host}/example/brain",
        'connection_id' => $credential->id,
    ]);
    DB::table('source_connections')->where('id', $credential->id)->update([
        'authority' => $host,
        'authority_key' => hash('sha256', $host),
    ]);

    $credential->refresh();
    expect(fn () => $credential->secret)->toThrow(DecryptException::class)
        ->and(fn () => $credential->username)->toThrow(DecryptException::class)
        ->and(fn () => app(ResolveGitAuthService::class)->forSource($source, $host))->toThrow(DecryptException::class);
    $rows = collect(app(GitCredentialsService::class)->listFor($organisation))->keyBy('id');
    expect($rows[$credential->id]['is_unusable'])->toBeTrue()
        ->and($rows[$credential->id]['username'])->toBeNull()
        ->and($rows[$healthy->id]['is_unusable'])->toBeFalse();

    Process::fake();
    $this->actingAs($seed['user'])->postJson(route('integrations.git-credentials.test', $credential), [
        'host' => $host,
        'remote_url' => $source->remote_url,
    ])->assertUnprocessable()->assertJsonValidationErrors('secret');
    Process::assertNothingRan();
});

it('stores a username-token credential and exposes active options for the host', function (): void {
    $seed = gitCredentialsAdmin();

    $this->actingAs($seed['user'])->post(route('integrations.git-credentials.store'), [
        'name' => 'Forgejo bot',
        'host' => 'github.com',
        'kind' => 'username_token',
        'username' => 'deploy-bot',
        'secret' => 'forgejo-pat-secret',
        'expires_at' => now()->addMonth()->toDateString(),
    ])->assertRedirect(route('repositories.index', ['tab' => 'connections']));

    $credential = GitCredential::query()->sole();

    expect($credential->kind->value)->toBe('username_token')
        ->and($credential->username)->toBe('deploy-bot');

    $options = app(GitCredentialsService::class)
        ->optionsFor($seed['organisation'], 'github.com');

    expect($options)->toHaveCount(1)
        ->and($options[0]['id'])->toBe($credential->id)
        ->and($options[0])->not->toHaveKey('secret');

    $auth = app(ResolveGitAuthService::class)->fromCredential($credential);

    expect($auth->username)->toBe('deploy-bot')
        ->and($auth->password)->toBe('forgejo-pat-secret');
});

it('refuses sync when the credential host does not match the remote', function (): void {
    config(['instituta.ingest.git_allowed_hosts' => 'github.com:443,gitlab.com:443']);

    $organisation = Organisation::factory()->create();
    $credential = GitCredential::factory()->create([
        'organisation_id' => $organisation->id,
        'host' => 'gitlab.com',
        'secret' => 'wrong-host-secret',
        'expires_at' => now()->addMonth(),
    ]);
    $source = Source::factory()->github()->create([
        'organisation_id' => $organisation->id,
        'remote_url' => 'https://github.com/acme/brain.git',
        'connection_id' => $credential->id,
    ]);

    Process::fake();

    $report = app(SourceSyncService::class)->sync($source);

    expect($report['message'])->toContain('host does not match')
        ->and($report['message'])->not->toContain('wrong-host-secret');

    Process::assertNothingRan();
});

it('syncs anonymously without a linked credential even when an instance token is configured', function (): void {
    config([
        'instituta.ingest.github_token' => 'env-fallback-token',
        'instituta.ingest.git_max_mib' => 1,
    ]);

    $organisation = Organisation::factory()->create();
    $source = Source::factory()->github()->create([
        'organisation_id' => $organisation->id,
        'remote_url' => 'https://github.com/acme/brain.git',
        'connection_id' => null,
    ]);

    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('github.com')->once()->andReturn(['8.8.8.8']);
    $this->app->instance(HostResolverContract::class, $resolver);
    $this->app->forgetInstance(RemoteUrlGuard::class);

    Process::fake(function (PendingProcess $process) {
        if (in_array('help', (array) $process->command, true)) {
            return Process::result(output: "http.curloptResolve\n");
        }

        return Process::result(errorOutput: 'remote: Repository not found.', exitCode: 1);
    });

    $report = app(SourceSyncService::class)->sync($source);

    expect($source->refresh()->sync_status)->toBe(SyncStatusEnum::Failed)
        ->and($report['reason'])->toBe('auth_required')
        ->and($report['message'])->not->toContain('env-fallback-token');

    Process::assertRan(function (PendingProcess $process): bool {
        return in_array('ls-remote', (array) $process->command, true)
            && ($process->environment['HOME'] ?? null) === '/dev/null'
            && ! is_string($process->environment['INSTITUTA_GIT_ASKPASS_PASSWORD'] ?? null)
            && ! is_string($process->environment['INSTITUTA_GIT_AUTH_HEADER'] ?? null);
    });
});

it('builds mail and database payloads for expiry notifications without the secret', function (): void {
    $credential = GitCredential::factory()->create([
        'name' => 'Ops token',
        'host' => 'github.com',
        'secret' => 'notify-secret-value',
        'expires_at' => now()->addDays(14),
    ]);

    $notification = new GitCredentialExpiringNotification(
        $credential,
        $credential->expires_at->toIso8601String(),
        14,
    );

    $mail = $notification->toMail(User::factory()->make());
    $payload = $notification->toArray(User::factory()->make());

    expect($mail->subject)->toContain('14')
        ->and($payload['type'])->toBe('git_credential_expiring')
        ->and($payload['git_credential_id'])->toBe($credential->id)
        ->and($payload['days_remaining'])->toBe(14)
        ->and(json_encode($payload))->not->toContain('notify-secret-value');
});

it('rejects github fine-grained credentials for a non-github host', function (): void {
    config(['instituta.ingest.git_allowed_hosts' => 'github.com:443,gitlab.com:443']);
    $seed = gitCredentialsAdmin();

    $this->actingAs($seed['user'])->post(route('integrations.git-credentials.store'), [
        'name' => 'Wrong host',
        'host' => 'gitlab.com',
        'kind' => 'github_fine_grained',
        'secret' => 'should-not-store',
        'expires_at' => now()->addMonth()->toDateString(),
    ])->assertSessionHasErrors('name');

    expect(GitCredential::query()->count())->toBe(0);
});

it('tests a credential without storing the secret on failure', function (): void {
    $seed = gitCredentialsAdmin();

    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('github.com')->once()->andReturn(['8.8.8.8']);
    $this->app->instance(HostResolverContract::class, $resolver);
    $this->app->forgetInstance(RemoteUrlGuard::class);

    Process::fake(function (PendingProcess $process) {
        if (in_array('help', (array) $process->command, true)) {
            return Process::result(output: "http.curloptResolve\n");
        }

        expect(implode(' ', (array) $process->command))->not->toContain('ephemeral-secret-token');

        return Process::result(errorOutput: 'Authentication failed for ephemeral-secret-token (raw probe output)', exitCode: 1);
    });

    $this->actingAs($seed['user'])
        ->postJson(route('integrations.git-credentials.test'), [
            'host' => 'github.com',
            'kind' => 'github_fine_grained',
            'secret' => 'ephemeral-secret-token',
            'remote_url' => 'https://github.com/acme/brain.git',
        ])
        ->assertOk()
        ->assertJsonPath('status', 'auth_failed')
        ->assertDontSee('ephemeral-secret-token')
        ->assertDontSee('raw probe output');

    expect(GitCredential::query()->count())->toBe(0);
    expect((string) json_encode(DB::table('activity_log')->pluck('properties')))->not->toContain('ephemeral-secret-token');
});

it('returns field errors for inputs missing from a new credential test', function (): void {
    $seed = gitCredentialsAdmin();
    Process::fake();

    $this->actingAs($seed['user'])
        ->postJson(route('integrations.git-credentials.test'), [
            'host' => 'github.com',
            'kind' => 'github_fine_grained',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.remote_url.0', 'Enter a repository URL to test the connection.')
        ->assertJsonPath('errors.secret.0', 'Enter a secret to test the connection.');

    Process::assertNothingRan();
});

it('uses saved authentication details for a stored secret and draft details for a replacement', function (
    ?string $replacement,
    GitCredentialKindEnum $kind,
    ?string $username,
    string $expectedUsername,
): void {
    $seed = gitCredentialsAdmin();
    $credential = GitCredential::factory()->create([
        'organisation_id' => $seed['organisation']->id,
        'kind' => GitCredentialKindEnum::UsernameToken,
        'username' => 'saved-git-user',
        'secret' => 'sample-saved-git-secret',
        'expires_at' => $replacement === null ? now()->addMonth() : now()->subSecond(),
    ]);

    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('github.com')->once()->andReturn(['8.8.8.8']);
    $this->app->instance(HostResolverContract::class, $resolver);
    $this->app->forgetInstance(RemoteUrlGuard::class);

    Process::fake(function (PendingProcess $process) use ($replacement, $credential, $expectedUsername) {
        if (in_array('help', (array) $process->command, true)) {
            return Process::result(output: "http.curloptResolve\n");
        }

        expect($process->environment['INSTITUTA_GIT_ASKPASS_PASSWORD'])->toBe($replacement ?? $credential->secret)
            ->and($process->environment['INSTITUTA_GIT_ASKPASS_USERNAME'])->toBe($expectedUsername);

        return Process::result();
    });

    $this->actingAs($seed['user'])
        ->postJson(route('integrations.git-credentials.test', $credential), [
            'host' => $credential->host,
            'kind' => $kind->value,
            'username' => $username,
            'secret' => $replacement,
            'remote_url' => 'https://github.com/acme/brain.git',
        ])
        ->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertDontSee($credential->secret)
        ->assertDontSee($replacement ?? $credential->secret);

    Process::assertRan(fn (PendingProcess $process): bool => in_array('ls-remote', (array) $process->command, true));

    expect($credential->refresh()->secret)->toBe('sample-saved-git-secret');
})->with([
    'stored kind' => [null, GitCredentialKindEnum::HttpsToken, 'draft-git-user', 'saved-git-user'],
    'stored username' => [null, GitCredentialKindEnum::UsernameToken, null, 'saved-git-user'],
    'typed replacement for an expired credential' => ['typed-replacement-secret', GitCredentialKindEnum::UsernameToken, 'draft-git-user', 'draft-git-user'],
]);

it('rejects an expired saved credential on the secret field before making a connection', function (): void {
    $seed = gitCredentialsAdmin();
    $credential = GitCredential::factory()->expired()->create(['organisation_id' => $seed['organisation']->id]);
    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldNotReceive('resolve');
    $this->app->instance(HostResolverContract::class, $resolver);
    $this->app->forgetInstance(RemoteUrlGuard::class);
    Process::fake();

    $this->actingAs($seed['user'])
        ->postJson(route('integrations.git-credentials.test', $credential), [
            'host' => $credential->host,
            'kind' => $credential->kind->value,
            'remote_url' => 'https://github.com/acme/brain.git',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.secret.0', 'The saved credential has expired. Enter a replacement secret to test the connection.');

    Process::assertNothingRan();
});

it('rejects tests of a stored credential from another organisation', function (): void {
    $seed = gitCredentialsAdmin();
    $credential = GitCredential::factory()->create();
    Process::fake();

    $this->actingAs($seed['user'])
        ->postJson(route('integrations.git-credentials.test', $credential), [
            'host' => $credential->host,
            'kind' => $credential->kind->value,
            'remote_url' => 'https://github.com/acme/brain.git',
        ])
        ->assertForbidden();

    Process::assertNothingRan();
});

it('keeps a stored secret scoped to its saved host', function (): void {
    config(['instituta.ingest.git_allowed_hosts' => 'github.com:443,gitlab.com:443']);
    $seed = gitCredentialsAdmin();
    $credential = GitCredential::factory()->create(['organisation_id' => $seed['organisation']->id]);
    Process::fake();

    $this->actingAs($seed['user'])
        ->postJson(route('integrations.git-credentials.test', $credential), [
            'host' => 'gitlab.com',
            'kind' => 'https_token',
            'remote_url' => 'https://gitlab.com/acme/brain.git',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.host.0', 'Select the saved host to test its stored secret.');

    Process::assertNothingRan();
});

it('records auth_required when git sync fails authentication', function (): void {
    config(['instituta.ingest.git_max_mib' => 1]);
    $organisation = Organisation::factory()->create();
    $credential = GitCredential::factory()->create([
        'organisation_id' => $organisation->id,
        'secret' => 'example-organisation-token',
    ]);
    $source = Source::factory()->github()->create([
        'organisation_id' => $organisation->id,
        'remote_url' => 'https://github.com/acme/private-brain.git',
        'connection_id' => $credential->id,
    ]);

    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('github.com')->once()->andReturn(['8.8.8.8']);
    $this->app->instance(HostResolverContract::class, $resolver);
    $this->app->forgetInstance(RemoteUrlGuard::class);

    Process::fake(function (PendingProcess $process) {
        if (in_array('help', (array) $process->command, true)) {
            return Process::result(output: "http.curloptResolve\n");
        }

        return Process::result(errorOutput: 'remote: Repository not found.', exitCode: 1);
    });

    $report = app(SourceSyncService::class)->sync($source);

    expect($report['reason'])->toBe('auth_required')
        ->and($report['auth_failure'])->toBe('not_visible')
        ->and($report['message'])->not->toContain('example-organisation-token');
});

it('refuses a test connection when the repository host does not match the credential host', function (): void {
    config(['instituta.ingest.git_allowed_hosts' => 'github.com:443,gitlab.com:443']);
    $seed = gitCredentialsAdmin();
    Process::fake();

    $this->actingAs($seed['user'])
        ->postJson(route('integrations.git-credentials.test'), [
            'host' => 'github.com',
            'kind' => 'https_token',
            'secret' => 'abcdefgh1234',
            'remote_url' => 'https://gitlab.com/acme/brain.git',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.remote_url.0', 'Enter a repository URL on the selected Git host.');

    Process::assertNothingRan();
});

it('refuses username_token tests without a username and when git lacks curloptResolve', function (): void {
    $seed = gitCredentialsAdmin();

    $this->actingAs($seed['user'])
        ->postJson(route('integrations.git-credentials.test'), [
            'host' => 'github.com',
            'kind' => 'username_token',
            'username' => '',
            'secret' => 'abcdefgh1234',
            'remote_url' => 'https://github.com/acme/brain.git',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('username');

    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('github.com')->once()->andReturn(['8.8.8.8']);
    $this->app->instance(HostResolverContract::class, $resolver);
    $this->app->forgetInstance(RemoteUrlGuard::class);

    Process::fake(fn () => Process::result(output: "http.version\n", exitCode: 0));

    $this->actingAs($seed['user'])
        ->postJson(route('integrations.git-credentials.test'), [
            'host' => 'github.com',
            'kind' => 'https_token',
            'secret' => 'abcdefgh1234',
            'remote_url' => 'https://github.com/acme/brain.git',
        ])
        ->assertOk()
        ->assertJsonPath('status', 'unavailable');
});

it('asks for an identity confirmation before every write to a Git credential', function (): void {
    $seed = gitCredentialsAdmin();
    $credential = GitCredential::factory()->create(['organisation_id' => $seed['organisation']->id, 'name' => 'Old name', 'secret' => 'original-secret-token']);
    $other = GitCredential::factory()->create(['organisation_id' => $seed['organisation']->id]);
    $foreign = GitCredential::factory()->create(['organisation_id' => Organisation::factory()->create()->id, 'secret' => 'foreign-secret-token']);
    $draft = ['name' => 'Renamed credential', 'host' => 'github.com', 'kind' => 'github_fine_grained', 'expires_at' => now()->addMonth()->toDateString()];
    $created = [...$draft, 'name' => 'New credential', 'secret' => 'created-secret-token'];
    $proofFor = fn (string $context): array => [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($context)['proof']];
    $this->withoutAutomaticIdentityConfirmation()->actingAs($seed['user']);

    // Without a proof nothing is created, changed or removed.
    $create = $this->postJson(route('integrations.git-credentials.store'), $created)->assertStatus(423)->json('context');
    $rename = $this->putJson(route('integrations.git-credentials.update', $credential), $draft)->assertStatus(423)->json('context');
    $this->putJson(route('integrations.git-credentials.update', $credential), [...$draft, 'secret' => 'replacement-secret-token'])->assertStatus(423);
    $revoke = $this->deleteJson(route('integrations.git-credentials.destroy', $credential))->assertStatus(423)->json('context');
    expect(GitCredential::query()->count())->toBe(3)
        ->and($credential->refresh()->only(['name', 'secret']))->toBe(['name' => 'Old name', 'secret' => 'original-secret-token']);

    // Another organisation's credential is refused without offering a confirmation.
    $this->putJson(route('integrations.git-credentials.update', $foreign), $draft)->assertForbidden();
    $this->deleteJson(route('integrations.git-credentials.destroy', $foreign))->assertForbidden();

    // A proof covers one credential and one draft.
    $renamed = $proofFor($rename);
    $this->deleteJson(route('integrations.git-credentials.destroy', $credential), [], $renamed)->assertStatus(423);
    $this->putJson(route('integrations.git-credentials.update', $other), $draft, $renamed)->assertStatus(423);
    $this->put(route('integrations.git-credentials.update', $credential), $draft, $renamed)->assertRedirect();
    expect($credential->refresh()->name)->toBe('Renamed credential');

    $this->post(route('integrations.git-credentials.store'), $created, $proofFor($create))->assertRedirect();
    expect(GitCredential::query()->where('name', 'New credential')->exists())->toBeTrue();

    // The rename changed the credential the removal was confirmed for.
    $this->deleteJson(route('integrations.git-credentials.destroy', $credential), [], $proofFor($revoke))->assertStatus(423);
    $revoke = $this->deleteJson(route('integrations.git-credentials.destroy', $credential))->assertStatus(423)->json('context');
    $this->delete(route('integrations.git-credentials.destroy', $credential), [], $proofFor($revoke))->assertRedirect();
    expect(GitCredential::query()->whereKey($credential->id)->exists())->toBeFalse()
        ->and($foreign->refresh()->secret)->toBe('foreign-secret-token');
});

it('asks for an identity confirmation before a source is bound to another Git credential', function (): void {
    $seed = gitCredentialsAdmin();
    $bound = GitCredential::factory()->create(['organisation_id' => $seed['organisation']->id, 'host' => 'github.com']);
    $replacement = GitCredential::factory()->create(['organisation_id' => $seed['organisation']->id, 'host' => 'github.com']);
    $foreign = GitCredential::factory()->create(['organisation_id' => Organisation::factory()->create()->id, 'host' => 'github.com']);
    $source = Source::factory()->github()->create([
        'organisation_id' => $seed['organisation']->id, 'remote_url' => 'https://github.com/acme/brain', 'connection_id' => $bound->id,
    ]);
    $form = [
        'name' => $source->name, 'provider' => $source->provider->value, 'remote_url' => $source->remote_url, 'ref' => 'main',
        'adapter' => $source->adapter->value, 'default_visibility' => $source->default_visibility->value,
    ];
    $this->withoutAutomaticIdentityConfirmation()->actingAs($seed['user']);

    // Keeping the credential is an ordinary edit.
    $this->put(route('repositories.update', $source), [...$form, 'git_credential_id' => $bound->id])->assertSessionHasNoErrors()->assertRedirect();

    // Swapping it, detaching it or binding a new source needs a proof, on every route that can do it.
    $swap = $this->putJson(route('repositories.update', $source), [...$form, 'git_credential_id' => $replacement->id])->assertStatus(423)->json('context');
    $this->putJson(route('repositories.update', $source), $form)->assertStatus(423);
    $this->postJson(route('sources.reconnect', $source), ['access_receipt' => 'receipt', 'git_credential_id' => $replacement->id])->assertStatus(423);
    $this->postJson(route('repositories.store'), [...$form, 'name' => 'Second', 'remote_url' => 'https://github.com/acme/second', 'git_credential_id' => $replacement->id])->assertStatus(423);
    $this->postJson(route('sources.store'), ['git_credential_id' => $replacement->id])->assertStatus(423);
    // An access check with a token would save it as a credential.
    $this->postJson(route('sources.check-access'), ['provider' => 'github', 'remote_url' => 'https://github.com/acme/private', 'secret' => 'github_pat_fixture_token'])
        ->assertStatus(423);
    expect($source->refresh()->connection_id)->toBe($bound->id)->and(Source::query()->count())->toBe(1)
        ->and(GitCredential::query()->count())->toBe(3);

    // Another organisation's credential is refused without offering a confirmation.
    $this->putJson(route('repositories.update', $source), [...$form, 'git_credential_id' => $foreign->id])->assertForbidden();
    $this->postJson(route('sources.reconnect', $source), ['access_receipt' => 'receipt', 'git_credential_id' => $foreign->id])->assertForbidden();
    $this->postJson(route('repositories.store'), [...$form, 'git_credential_id' => $foreign->id])->assertForbidden();

    // The proof is for this source and this credential.
    $proof = [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($swap)['proof']];
    $this->putJson(route('repositories.update', $source), [...$form, 'ref' => 'other', 'git_credential_id' => $replacement->id], $proof)->assertStatus(423);
    $this->put(route('repositories.update', $source), [...$form, 'git_credential_id' => $replacement->id], $proof)->assertSessionHasNoErrors()->assertRedirect();
    expect($source->refresh()->connection_id)->toBe($replacement->id);
});

it('decides a credential change from the stored source inside the write, and from what the write will store', function (): void {
    $seed = gitCredentialsAdmin();
    $bound = GitCredential::factory()->create(['organisation_id' => $seed['organisation']->id, 'host' => 'github.com']);
    $replacement = GitCredential::factory()->create(['organisation_id' => $seed['organisation']->id, 'host' => 'github.com']);
    $source = Source::factory()->github()->create([
        'organisation_id' => $seed['organisation']->id, 'remote_url' => 'https://github.com/acme/brain', 'connection_id' => $bound->id,
    ]);
    $form = [
        'name' => $source->name, 'provider' => $source->provider->value, 'remote_url' => $source->remote_url, 'ref' => 'main',
        'adapter' => $source->adapter->value, 'default_visibility' => $source->default_visibility->value,
    ];
    $this->withoutAutomaticIdentityConfirmation()->actingAs($seed['user']);

    // A local source stores no credential: sending the bound one still detaches it, so it is confirmed.
    $this->putJson(route('repositories.update', $source), [...$form, 'provider' => 'local', 'git_credential_id' => $bound->id])->assertStatus(423);

    // A request that was let through as an ordinary edit finds another credential stored when it writes.
    $this->withoutMiddleware(RequireIdentityConfirmationMiddleware::class);
    $this->put(route('repositories.update', $source), [...$form, 'git_credential_id' => $replacement->id])->assertSessionHasErrors('git_credential_id');
    $this->post(route('sources.reconnect', $source), ['access_receipt' => 'receipt', 'git_credential_id' => $replacement->id])
        ->assertSessionHasErrors('git_credential_id');
    expect($source->refresh()->connection_id)->toBe($bound->id);
});
