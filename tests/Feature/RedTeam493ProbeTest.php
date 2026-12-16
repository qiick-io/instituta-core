<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\RoleEnum;
use App\Models\GitCredential;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use App\Notifications\GitCredentialExpiringNotification;
use App\Services\ResolveGitAuthService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;

/**
 * Claude red-team probes for PR #493 (git credentials). Kept as regression coverage.
 */
beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

function redTeam493Admin(?Organisation $organisation = null): array
{
    $organisation ??= Organisation::factory()->create();
    $user = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin, $organisation->id);
    $principal = $user->principals()->where('organisation_id', $organisation->id)->firstOrFail();
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'role' => BrainRoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    return [$organisation, $user];
}

function redTeam493FakeDns(string $host, array $ips): void
{
    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with($host)->andReturn($ips);
    app()->instance(HostResolverContract::class, $resolver);
    app()->forgetInstance(RemoteUrlGuard::class);
}

/** @param  callable(PendingProcess): ProcessResult  $onRemote */
function redTeam493FakeGit(callable $onRemote): void
{
    Process::fake(function (PendingProcess $process) use ($onRemote) {
        if (in_array('help', (array) $process->command, true)) {
            return Process::result(output: "http.curloptResolve\n");
        }

        return $onRemote($process);
    });
}

it('P1 does not flash the secret into the plaintext session on a validation error', function (): void {
    [, $user] = redTeam493Admin();

    $response = $this->actingAs($user)
        ->from(route('integrations.index'))
        ->post(route('integrations.git-credentials.store'), [
            'name' => 'Acme',
            'host' => 'github.com',
            'kind' => 'github_fine_grained',
            'secret' => 'ghp_flash-me-please-1234',
            'expires_at' => now()->subDay()->toDateString(),
        ]);

    $response->assertSessionHasErrors('expires_at');
    expect(session()->getOldInput('secret'))->toBeNull();
});

it('P2 forbids an admin of org A from updating or revoking a credential of org B where they are only a member', function (): void {
    [, $user] = redTeam493Admin();
    $organisationB = Organisation::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($user, $organisationB, BrainRoleEnum::Member);
    $foreign = GitCredential::factory()->create(['organisation_id' => $organisationB->id, 'host' => 'github.com']);

    $this->actingAs($user)->put(route('integrations.git-credentials.update', $foreign), [
        'name' => 'hijacked', 'host' => 'github.com', 'kind' => 'github_fine_grained',
        'secret' => 'attacker-token-1234', 'expires_at' => now()->addYears(5)->toDateString(),
    ])->assertForbidden();
    $updated = GitCredential::query()->find($foreign->id);
    $this->actingAs($user)->delete(route('integrations.git-credentials.destroy', $foreign))->assertForbidden();

    expect($updated->name)->not->toBe('hijacked')
        ->and($updated->secret)->not->toBe('attacker-token-1234')
        ->and(GitCredential::query()->whereKey($foreign->id)->exists())->toBeTrue();
});

it('P3 forbids an admin from touching a credential of an organisation they have no principal in', function (): void {
    [, $user] = redTeam493Admin();
    $foreign = GitCredential::factory()->create(['organisation_id' => Organisation::factory()->create()->id, 'host' => 'github.com']);

    $this->actingAs($user)->put(route('integrations.git-credentials.update', $foreign), [
        'name' => 'x', 'host' => 'github.com', 'kind' => 'github_fine_grained',
        'expires_at' => now()->addYear()->toDateString(),
    ])->assertForbidden();
    $this->actingAs($user)->delete(route('integrations.git-credentials.destroy', $foreign))->assertForbidden();
});

it('P4 denies non-admins every credential route including test connection', function (string $role): void {
    $organisation = Organisation::factory()->create();
    $user = assignOrganisationRole(User::factory()->create(), $role, $organisation->id);
    $credential = GitCredential::factory()->create(['organisation_id' => $organisation->id, 'host' => 'github.com']);
    Process::fake();

    $this->actingAs($user)->get(route('integrations.index'))->assertForbidden();
    $this->actingAs($user)->postJson(route('integrations.git-credentials.test'), [
        'host' => 'github.com', 'kind' => 'github_fine_grained', 'secret' => 'abcdefgh1234',
        'remote_url' => 'https://github.com/a/b.git',
    ])->assertForbidden();
    $this->actingAs($user)->delete(route('integrations.git-credentials.destroy', $credential))->assertForbidden();
    Process::assertNothingRan();
})->with(fn () => array_values(array_filter(
    array_map(fn (RoleEnum $roleCase) => $roleCase->value, RoleEnum::cases()),
    fn (string $roleName) => ! in_array($roleName, [RoleEnum::Admin->value, RoleEnum::SuperAdmin->value], true),
)));

it('P5 refuses test connection to a non-allowlisted host without running git', function (): void {
    [, $user] = redTeam493Admin();
    Process::fake();

    $this->actingAs($user)->postJson(route('integrations.git-credentials.test'), [
        'host' => 'github.com', 'kind' => 'https_token', 'secret' => 'abcdefgh1234',
        'remote_url' => 'https://169.254.169.254.nip.io/latest/meta-data',
    ])->assertUnprocessable()->assertJsonValidationErrors('remote_url');

    Process::assertNothingRan();
});

it('P6 refuses test connection when an allowlisted host resolves to a private address', function (): void {
    [, $user] = redTeam493Admin();
    redTeam493FakeDns('github.com', ['169.254.169.254']);
    Process::fake();

    $this->actingAs($user)->postJson(route('integrations.git-credentials.test'), [
        'host' => 'github.com', 'kind' => 'https_token', 'secret' => 'abcdefgh1234',
        'remote_url' => 'https://github.com/a/b.git',
    ])->assertUnprocessable()->assertJsonValidationErrors('remote_url');
    Process::assertNothingRan();
});

it('P7 pins DNS, disables redirects and keeps the secret off argv in test connection', function (): void {
    [, $user] = redTeam493Admin();
    redTeam493FakeDns('github.com', ['140.82.112.3']);
    redTeam493FakeGit(fn () => Process::result(errorOutput: 'fatal: Authentication failed abcdefgh-test-secret', exitCode: 1));

    $response = $this->actingAs($user)->postJson(route('integrations.git-credentials.test'), [
        'host' => 'github.com', 'kind' => 'https_token', 'secret' => 'abcdefgh-test-secret',
        'remote_url' => 'https://github.com/a/b.git',
    ])->assertOk();

    expect($response->getContent())->not->toContain('abcdefgh-test-secret');
    Process::assertRan(function (PendingProcess $process): bool {
        $argv = implode(' ', (array) $process->command);

        return str_contains($argv, 'http.curloptResolve=github.com:443:140.82.112.3')
            && str_contains($argv, 'http.followRedirects=false')
            && ! str_contains($argv, 'abcdefgh-test-secret');
    });
});

it('P8 strips inherited GIT_* and proxy env and the global git config in test connection like sync does', function (): void {
    [, $user] = redTeam493Admin();
    redTeam493FakeDns('github.com', ['140.82.112.3']);
    putenv('GIT_SSL_NO_VERIFY=1');
    putenv('GIT_CONFIG_PARAMETERS=\'credential.helper\'=\'store\'');
    $seen = null;
    redTeam493FakeGit(function (PendingProcess $process) use (&$seen) {
        $seen = $process->environment;

        return Process::result(exitCode: 0);
    });

    try {
        $this->actingAs($user)->postJson(route('integrations.git-credentials.test'), [
            'host' => 'github.com', 'kind' => 'https_token', 'secret' => 'abcdefgh1234',
            'remote_url' => 'https://github.com/a/b.git',
        ])->assertOk();
    } finally {
        putenv('GIT_SSL_NO_VERIFY');
        putenv('GIT_CONFIG_PARAMETERS');
    }

    expect($seen)->toHaveKey('GIT_SSL_NO_VERIFY')
        ->and($seen['GIT_SSL_NO_VERIFY'] ?? null)->toBeFalse()
        ->and($seen['GIT_CONFIG_PARAMETERS'] ?? null)->toBeFalse()
        ->and($seen['GIT_CONFIG_GLOBAL'] ?? null)->toBe('/dev/null');
});

it('P9 still decrypts a credential after APP_KEY rotation with APP_PREVIOUS_KEYS', function (): void {
    $oldKey = 'base64:'.base64_encode(Encrypter::generateKey('AES-256-CBC'));
    config(['app.key' => $oldKey, 'app.previous_keys' => []]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');

    $organisation = Organisation::factory()->create();
    $credential = GitCredential::factory()->create(['organisation_id' => $organisation->id, 'secret' => 'rotate-me-secret']);

    $newKey = 'base64:'.base64_encode(Encrypter::generateKey('AES-256-CBC'));
    config(['app.key' => $newKey, 'app.previous_keys' => [$oldKey]]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');

    $fresh = GitCredential::query()->findOrFail($credential->id);
    expect(app(ResolveGitAuthService::class)->fromCredential($fresh)->password)->toBe('rotate-me-secret');
});

it('P10 keeps the secret out of the activity log, JSON, and source payloads', function (): void {
    [$organisation, $user] = redTeam493Admin();

    $this->actingAs($user)->post(route('integrations.git-credentials.store'), [
        'name' => 'Acme', 'host' => 'github.com', 'kind' => 'github_fine_grained',
        'secret' => 'first-secret-value-xyz', 'expires_at' => now()->addMonth()->toDateString(),
    ])->assertRedirect();
    $credential = GitCredential::query()->sole();
    $this->actingAs($user)->put(route('integrations.git-credentials.update', $credential), [
        'name' => 'Acme', 'host' => 'github.com', 'kind' => 'github_fine_grained',
        'secret' => 'second-secret-value-xyz', 'expires_at' => now()->addMonth()->toDateString(),
    ])->assertRedirect();

    $audit = (string) json_encode(DB::table('activity_log')->get());
    $raw = DB::table('source_connections')->value('access_token_ciphertext');
    expect($audit)->not->toContain('secret-value-xyz')
        ->and($audit)->not->toContain((string) $raw)
        ->and(json_encode($credential->fresh()))->not->toContain('secret-value-xyz');

    $source = Source::factory()->github()->create([
        'organisation_id' => $organisation->id,
        'remote_url' => 'https://github.com/acme/brain.git',
        'connection_id' => $credential->id,
    ]);
    expect(json_encode($source->load('gitCredential')))->not->toContain('secret-value-xyz');

    $page = $this->actingAs($user)->get(route('repositories.index'))->assertOk()->getContent();
    expect($page)->not->toContain('secret-value-xyz');
});

it('P11 rejects a foreign organisation connection at the database and credential resolution boundaries', function (): void {
    $organisationA = Organisation::factory()->create();
    $organisationB = Organisation::factory()->create();
    $credential = GitCredential::factory()->create(['organisation_id' => $organisationB->id, 'host' => 'github.com']);
    $source = Source::factory()->github()->create([
        'organisation_id' => $organisationA->id,
        'remote_url' => 'https://github.com/acme/brain.git',
    ]);

    expect(fn () => DB::transaction(fn () => DB::table('sources')->where('id', $source->id)->update(['connection_id' => $credential->id])))
        ->toThrow(QueryException::class);
    $source->connection_id = $credential->id;
    expect(fn () => app(ResolveGitAuthService::class)->forSource($source, 'github.com'))
        ->toThrow(RuntimeException::class, 'no longer exists');
});

it('P12 an expired credential cannot be linked to a source', function (): void {
    [$organisation, $user] = redTeam493Admin();
    $expired = GitCredential::factory()->expired()->create(['organisation_id' => $organisation->id, 'host' => 'github.com']);

    $this->actingAs($user)->post(route('repositories.store'), [
        'name' => 'Brain', 'provider' => 'github', 'remote_url' => 'https://github.com/acme/brain',
        'ref' => 'main', 'adapter' => 'instituta', 'default_visibility' => 'internal', 'is_shared' => false,
        'git_credential_id' => $expired->id,
    ])->assertSessionHasErrors('git_credential_id');
});

it('P13 does not expose credential metadata to non-manager source viewers', function (): void {
    $organisation = Organisation::factory()->create();
    GitCredential::factory()->create(['organisation_id' => $organisation->id, 'host' => 'github.com', 'secret_hint' => 'HINT']);
    $user = assignOrganisationRole(User::factory()->create(), RoleEnum::Reader, $organisation->id);
    $principal = $user->principals()->where('organisation_id', $organisation->id)->firstOrFail();
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'role' => BrainRoleEnum::Member,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    $this->actingAs($user)->get(route('repositories.index'))
        ->assertInertia(fn ($page) => $page
            ->where('canManage', false)
            ->where('gitCredentials', []));
});

it('P14 keeps the secret out of the queued expiry notification payload', function (): void {
    $credential = GitCredential::factory()->create(['organisation_id' => Organisation::factory()->create()->id, 'secret' => 'queued-secret-value']);
    $credential->secret;

    $payload = serialize(new GitCredentialExpiringNotification($credential, now()->toIso8601String(), 1));
    expect($payload)->not->toContain('queued-secret-value');
});
