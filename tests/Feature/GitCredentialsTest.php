<?php

declare(strict_types=1);

use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Enums\SourceProviderEnum;
use App\Models\GitCredential;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Source;
use App\Models\User;
use App\Notifications\GitCredentialExpiringNotification;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\SourceSyncService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Crypt;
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
    ])->assertRedirect(route('integrations.index'));

    $credential = GitCredential::query()->sole();
    $raw = DB::table('git_credentials')->where('id', $credential->id)->value('secret');

    expect($raw)->not->toBe('ghs_super-secret-token-value')
        ->and(Crypt::decryptString((string) $raw))->toBe('ghs_super-secret-token-value')
        ->and($credential->secret_hint)->toBe('alue');

    $this->actingAs($seed['user'])->get(route('integrations.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('settings/integrations')
            ->has('credentials', 1)
            ->where('credentials.0.secret_hint', 'alue')
            ->missing('credentials.0.secret'));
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
    ])->assertSessionHasErrors('git_credential_id');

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
        'git_credential_id' => $credential->id,
    ]);

    Process::fake();

    $report = app(SourceSyncService::class)->sync($source);

    expect($report['message'])->toContain('expired')
        ->and($report['message'])->not->toContain('expired-secret-token');

    Process::assertNothingRan();
});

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
        'git_credential_id' => $credential->id,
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

        return in_array('clone', (array) $process->command, true)
            && ! str_contains($arguments, 'live-secret-token')
            && ($process->environment['INSTITUTA_GIT_ASKPASS_PASSWORD'] ?? null) === 'live-secret-token'
            && isset($process->environment['GIT_ASKPASS']);
    });
});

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

it('forbids readers from managing git credentials', function (): void {
    $organisation = Organisation::factory()->create();
    $reader = assignOrganisationRole(User::factory()->create(), RoleEnum::Reader, $organisation->id);

    $this->actingAs($reader)->get(route('integrations.index'))->assertForbidden();
});
