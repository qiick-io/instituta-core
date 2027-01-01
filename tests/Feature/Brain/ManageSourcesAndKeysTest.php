<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\PrincipalTypeEnum;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\SyncStatusEnum;
use App\Jobs\SyncSourceJob;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\GitCredential;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Source;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Mcp\Enums\ProtocolVersion;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;

/**
 * Owners manage sources and API keys from the web UI (#201).
 */
beforeEach(function (): void {
    $this->withoutVite();
    setIngestDenylist(['acme', 'globex', 'initech']);
    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
});

function organisationMember(Organisation $organisation): User
{
    $member = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($member, $organisation, RoleEnum::Member);

    return $member;
}

/**
 * @return array<string, mixed>
 */
function githubSourcePayload(array $overrides = []): array
{
    return [
        'name' => 'Company brain',
        'provider' => 'github',
        'remote_url' => 'https://github.com/example/brain',
        'ref' => 'main',
        'adapter' => 'instituta',
        'default_visibility' => 'internal',
        'is_shared' => false,
        ...$overrides,
    ];
}

it('lets owners add a source with the provider defaults and refuses members', function (): void {
    Queue::fake([SyncSourceJob::class]);
    $credential = GitCredential::factory()->create(['organisation_id' => $this->organisation->id, 'host' => 'github.com']);
    $this->actingAs($this->owner)->get(route('repositories.index'))->assertInertia(fn (Assert $page) => $page->where('canManage', true));

    $this->actingAs($this->owner)
        ->post(route('repositories.store'), githubSourcePayload(['git_credential_id' => $credential->id]))
        ->assertRedirect(route('repositories.index'));

    $source = Source::query()->sole();
    expect($source->organisation_id)->toBe($this->organisation->id)
        ->and($source->scope_type)->toBe(ScopeTypeEnum::Organisation)
        ->and($source->sync_interval_minutes)->toBe(15)
        ->and($source->is_shared)->toBeFalse();
    $member = organisationMember($this->organisation);
    $this->actingAs($member)->get(route('repositories.index'))->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    $this->actingAs($member)->post(route('repositories.store'), githubSourcePayload(['name' => 'Other']))->assertForbidden();

    Queue::assertPushed(SyncSourceJob::class, 1);
    Queue::assertPushed(SyncSourceJob::class, fn (SyncSourceJob $job): bool => $job->sourceId === $source->id && $source->refresh()->sync_status === SyncStatusEnum::Queued);
});

it('requires a separate web permission and audits source visibility and sharing changes', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $company = Company::factory()->client()->for($this->organisation)->create();
    $source = Source::factory()->github()->for($this->organisation)->create([
        'scope_type' => ScopeTypeEnum::Company, 'company_id' => $company->id,
    ]);
    $url = route('repositories.update', $source);
    $payload = githubSourcePayload([
        'remote_url' => $source->remote_url, 'is_shared' => true, 'default_visibility' => 'public',
    ]);
    $this->actingAs($this->owner)->put($url, $payload)->assertForbidden();
    $this->actingAs(grantInstanceSuperAdmin($this->owner))->put($url, $payload)->assertSessionHasNoErrors();
    $this->assertDatabaseHas('sources', ['id' => $source->id, 'is_shared' => true, 'default_visibility' => 'public']);
    $this->assertDatabaseHas('activity_log', [
        'event' => 'source.disclosure_changed', 'subject_id' => $source->id, 'causer_id' => $this->owner->id,
    ]);
});

it('offers source creation in the brain only to an owner', function (string $route): void {
    $credential = GitCredential::factory()->create([
        'organisation_id' => $this->organisation->id,
        'host' => 'github.com',
    ]);

    $this->actingAs($this->owner)->get(route($route))->assertInertia(fn (Assert $page) => $page
        ->where('hasSources', false)
        ->where('sourceCreation.gitCredentials.0.id', $credential->id)
        ->missing('sourceCreation.gitCredentials.0.secret'));

    $this->actingAs(organisationMember($this->organisation))->get(route($route))
        ->assertInertia(fn (Assert $page) => $page->where('sourceCreation', null));
})->with(['explorer.index', 'graph']);

it('returns to the originating brain page and reports the first sync there', function (string $origin, string $route): void {
    Queue::fake([SyncSourceJob::class]);
    $credential = GitCredential::factory()->create(['organisation_id' => $this->organisation->id, 'host' => 'github.com']);

    $this->actingAs($this->owner)->post(route('repositories.store'), githubSourcePayload([
        'return_to' => $origin,
        'git_credential_id' => $credential->id,
    ]))->assertRedirect(route($route));

    $source = Source::query()->sole();
    Queue::assertPushed(SyncSourceJob::class, fn (SyncSourceJob $job): bool => $job->sourceId === $source->id);
    $this->get(route($route))->assertInertia(fn (Assert $page) => $page
        ->where('hasSources', true)
        ->where('firstSync.name', $source->name)
        ->where('firstSync.status', 'queued'));

    $source->update(['sync_status' => SyncStatusEnum::Ok]);
    Item::factory()->create(['organisation_id' => $this->organisation->id, 'source_id' => $source->id]);
    $this->get(route($route))->assertInertia(function (Assert $page) use ($origin): void {
        $page->where('firstSync.status', 'ok');

        if ($origin === 'graph') {
            $page->where('isOverview', true)->where('areaCounts', fn ($counts): bool => $counts->sum() === 1);
        } else {
            $page->has('nodes', 1);
        }
    });
})->with([['explorer', 'explorer.index'], ['graph', 'graph']]);

it('shows a Credential field error instead of saving a source without the required credential', function (): void {
    GitCredential::factory()->create([
        'organisation_id' => $this->organisation->id,
        'host' => 'github.com',
        'name' => 'Knowledge',
    ]);
    Queue::fake([SyncSourceJob::class]);
    fakeSourceCredentialProbe(requiresCredential: true);

    $this->actingAs($this->owner)->fromRoute('explorer.index')
        ->post(route('repositories.store'), githubSourcePayload(['return_to' => 'explorer']))
        ->assertRedirect(route('explorer.index'))
        ->assertSessionHasErrors(['git_credential_id' => 'This repository needs a Git credential: choose Knowledge or add one.']);

    expect(Source::query()->count())->toBe(0);
    Queue::assertNotPushed(SyncSourceJob::class);
});

/** Fake the host resolution and access result so a source form never contacts GitHub in tests. */
function fakeSourceCredentialProbe(bool $requiresCredential): void
{
    config(['instituta.ingest.github_token' => 'example-instance-proposal-token']);
    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('github.com')->once()->andReturn(['8.8.8.8']);
    app()->instance(HostResolverContract::class, $resolver);
    app()->forgetInstance(RemoteUrlGuard::class);
    Process::fake(function (PendingProcess $process) use ($requiresCredential) {
        if (in_array('help', (array) $process->command, true)) {
            return Process::result(output: "http.curloptResolve\n");
        }

        expect($process->environment['INSTITUTA_GIT_ASKPASS_PASSWORD'] ?? null)->not->toBeString()
            ->and($process->environment['INSTITUTA_GIT_AUTH_HEADER'] ?? null)->not->toBeString();

        return $requiresCredential
            ? Process::result(errorOutput: 'fatal: could not read Username for https://github.com: terminal prompts disabled', exitCode: 128)
            : Process::result();
    });
}

it('allows public Git repositories and blocks an anonymous authentication challenge', function (string $provider, bool $requiresCredential): void {
    Queue::fake([SyncSourceJob::class]);
    fakeSourceCredentialProbe($requiresCredential);

    $response = $this->actingAs($this->owner)->post(route('repositories.store'), githubSourcePayload(['provider' => $provider]));

    if ($requiresCredential) {
        $response->assertSessionHasErrors('git_credential_id');
        expect(Source::query()->count())->toBe(0);
    } else {
        $response->assertRedirect(route('repositories.index'));
        expect(Source::query()->sole()->connection_id)->toBeNull();
    }

    Process::assertRan(fn (PendingProcess $process): bool => in_array('ls-remote', (array) $process->command, true));
})->with(['git', 'github'])->with([true, false]);

it('checks an edited repository anonymously when no organisation credential is selected', function (): void {
    $source = Source::factory()->github()->create(['organisation_id' => $this->organisation->id]);
    fakeSourceCredentialProbe(requiresCredential: true);

    $this->actingAs($this->owner)->fromRoute('repositories.index')
        ->put(route('repositories.update', $source), githubSourcePayload(['remote_url' => 'https://github.com/example/changed']))
        ->assertSessionHasErrors('git_credential_id');

    expect($source->fresh()->remote_url)->toBe($source->remote_url);
    Process::assertRan(fn (PendingProcess $process): bool => in_array('ls-remote', (array) $process->command, true));
});

it('validates the location and refuses denylisted sources', function (): void {
    $this->actingAs($this->owner)
        ->post(route('repositories.store'), githubSourcePayload(['remote_url' => '']))
        ->assertSessionHasErrors('remote_url');

    $this->actingAs($this->owner)
        ->post(route('repositories.store'), githubSourcePayload(['remote_url' => 'https://github.com/example/globex-docs']))
        ->assertSessionHasErrors('name');

    expect(Source::query()->count())->toBe(0);
});

it('limits source creation and manual sync to a shared budget per owner', function (): void {
    Queue::fake([SyncSourceJob::class]);
    $sources = Source::factory()->github()->count(9)->create(['organisation_id' => $this->organisation->id]);
    $credential = GitCredential::factory()->create(['organisation_id' => $this->organisation->id, 'host' => 'github.com']);
    $payload = githubSourcePayload(['git_credential_id' => $credential->id]);
    $this->actingAs($this->owner);

    foreach ($sources as $source) {
        $this->post(route('repositories.sync', $source))->assertRedirect(route('repositories.index'));
    }

    $this->post(route('repositories.store'), $payload)->assertRedirect(route('repositories.index'));
    $this->post(route('repositories.store'), [...$payload, 'name' => 'Throttled source'])
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');
    $this->post(route('repositories.sync', $sources->firstOrFail()))
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');

    expect(Source::query()->count())->toBe(10);
    Queue::assertPushed(SyncSourceJob::class, 10);

    $anotherOwner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($anotherOwner, $this->organisation, RoleEnum::Owner);
    $this->actingAs($anotherOwner)
        ->post(route('repositories.store'), [...$payload, 'name' => 'Another owner source'])
        ->assertRedirect(route('repositories.index'));
});

it('lets owners edit, sync and remove a source, and nobody else', function (): void {
    Queue::fake();
    $credential = GitCredential::factory()->create(['organisation_id' => $this->organisation->id, 'host' => 'github.com']);
    $source = Source::factory()->github()->create(['organisation_id' => $this->organisation->id, 'sync_interval_minutes' => 15, 'connection_id' => $credential->id]);
    $item = Item::factory()->create(['organisation_id' => $this->organisation->id, 'source_id' => $source->id]);
    $outsider = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($outsider, Organisation::factory()->create(), RoleEnum::Owner);

    $this->actingAs($outsider)->put(route('repositories.update', $source), githubSourcePayload())->assertForbidden();
    $this->actingAs(organisationMember($this->organisation))->post(route('repositories.sync', $source))->assertForbidden();

    $this->actingAs($this->owner)
        ->put(route('repositories.update', $source), githubSourcePayload(['name' => 'Renamed', 'ref' => 'develop', 'sync_interval_minutes' => 0, 'git_credential_id' => $credential->id]))
        ->assertRedirect(route('repositories.index'));
    expect($source->fresh()->name)->toBe('Renamed')
        ->and($source->fresh()->ref)->toBe('develop')
        ->and($source->fresh()->sync_interval_minutes)->toBeNull();

    $this->actingAs($this->owner)->post(route('repositories.sync', $source))->assertRedirect(route('repositories.index'));
    Queue::assertPushed(SyncSourceJob::class, fn (SyncSourceJob $job): bool => $job->sourceId === $source->id && $job->isForced);

    $this->actingAs($outsider)->delete(route('repositories.destroy', $source))->assertForbidden();
    $this->actingAs($this->owner)->delete(route('repositories.destroy', $source))->assertRedirect(route('repositories.index'));

    expect(Source::query()->find($source->id))->toBeNull()
        ->and(Item::query()->find($item->id))->toBeNull();
});

it('creates a key for a new agent, shows the secret once and stores only its hash', function (): void {
    $this->actingAs($this->owner)
        ->post(route('api-keys.store'), [
            'scope_type' => 'organisation', 'scope_id' => $this->organisation->id,
            'name' => 'Cursor laptop',
            'principal' => 'agent',
            'agent_name' => 'Cursor',
            'role' => 'member',
            'max_visibility' => 'internal',
            'can_write' => false,
            'expires_at' => now()->addMonth()->toDateString(),
        ])
        ->assertRedirect(route('api-keys.index'));

    $agent = Principal::query()->where('type', PrincipalTypeEnum::Agent)->sole();
    $key = ApiKey::query()->sole();

    expect($agent->owner_principal_id)->toBe($this->owner->principals()->sole()->id)
        ->and($agent->name)->toBe('Cursor')
        ->and(brainGrantsFor($agent)->sole()->role)->toBe(RoleEnum::Member)
        ->and($key->owner_principal_id)->toBe($agent->id)
        ->and($key->scopes)->toBe([ApiKeyScopeEnum::BrainRead->value])
        ->and($key->expires_at)->not->toBeNull();

    $page = $this->actingAs($this->owner)
        ->get(route('api-keys.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->missing('plainTextKey')
            ->hasFlash('plain_text_api_key')
            ->hasFlash('api_key_name', 'Cursor laptop')
            ->where('keys.0.principal_name', 'Cursor')
            ->where('keys.0.principal_type', 'agent'));

    $plain = $page->viewData('page')['flash']['plain_text_api_key'];
    expect($plain)->toBeString()->toStartWith(ApiKey::DEFAULT_PREFIX);
    expect($key->key_hash)->not->toContain($plain);

    $this->actingAs($this->owner)
        ->get(route('api-keys.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->missing('plainTextKey')
            ->missingFlash('plain_text_api_key'));
});

it('hands the new secret to the keys page through the session', function (): void {
    $this->actingAs($this->owner)
        ->post(route('api-keys.store'), [
            'scope_type' => 'organisation', 'scope_id' => $this->organisation->id,
            'name' => 'Mine',
            'principal' => 'me',
            'role' => 'owner',
            'max_visibility' => 'restricted',
            'expires_at' => now()->addDays(90)->toDateString(),
        ])
        ->assertInertiaFlash('api_key_name', 'Mine')
        ->assertInertiaFlash('plain_text_api_key');

    expect(ApiKey::query()->sole()->owner_principal_id)->toBe($this->owner->principals()->sole()->id)
        ->and(ApiKey::query()->sole()->expires_at?->toDateString())->toBe(now()->addDays(90)->toDateString());

    $plain = $this->get(route('api-keys.index'))->viewData('page')['flash']['plain_text_api_key'];
    expect($plain)->toBeString()->toStartWith(ApiKey::DEFAULT_PREFIX);
    expect(ApiKey::query()->sole()->key_hash)->not->toContain($plain);
});

it('refuses a write key for the guest role, and members entirely', function (): void {
    $this->actingAs($this->owner)
        ->post(route('api-keys.store'), [
            'scope_type' => 'organisation', 'scope_id' => $this->organisation->id,
            'name' => 'Writer', 'principal' => 'agent', 'agent_name' => 'Bot', 'role' => 'guest',
            'max_visibility' => 'internal', 'can_write' => true, 'expires_at' => now()->addDay()->toIso8601String(),
        ])
        ->assertSessionHasErrors(['scopes' => 'Guest keys cannot hold brain:write.'])
        ->assertSessionDoesntHaveErrors(['name']);

    expect(ApiKey::query()->count())->toBe(0)
        ->and(Principal::query()->where('type', PrincipalTypeEnum::Agent)->count())->toBe(0);

    $this->actingAs(organisationMember($this->organisation))
        ->post(route('api-keys.store'), ['scope_type' => 'organisation', 'scope_id' => $this->organisation->id, 'name' => 'Nope', 'principal' => 'me', 'role' => 'member', 'max_visibility' => 'internal'])
        ->assertSessionHasErrors('scope_id');
});

it('rejects missing and out-of-range expiries for every key holder', function (string $principal, ?int $expiryDays): void {
    config(['instituta.mcp.api_key_max_lifetime_days' => 30]);

    $this->actingAs($this->owner)
        ->post(route('api-keys.store'), [
            'scope_type' => 'organisation', 'scope_id' => $this->organisation->id,
            'name' => 'MCP agent',
            'principal' => $principal,
            'agent_name' => 'MCP client',
            'role' => 'member',
            'max_visibility' => 'internal',
            'expires_at' => $expiryDays === null ? null : now()->addDays($expiryDays)->toDateString(),
        ])
        ->assertSessionHasErrors(['expires_at']);

    expect(ApiKey::query()->count())->toBe(0)
        ->and(Principal::query()->where('type', PrincipalTypeEnum::Agent)->count())->toBe(0);
})->with(['me', 'agent'])->with(['missing' => [null], 'today' => [0], 'beyond the configured limit' => [31]]);

it('issues a key for the full configured agent lifetime that MCP accepts', function (): void {
    $this->freezeSecond();
    config(['instituta.mcp.enabled' => true, 'instituta.mcp.api_key_max_lifetime_days' => 30]);
    $deadline = now()->addDays(30);

    $this->actingAs($this->owner)->get(route('api-keys.index'))
        ->assertInertia(fn (Assert $page) => $page->where('keyExpiry', [
            'defaultDate' => $deadline->toDateString(),
            'maximumDate' => $deadline->toDateString(),
            'maximumDays' => 30,
        ]));

    $this->post(route('api-keys.store'), [
        'scope_type' => 'organisation', 'scope_id' => $this->organisation->id,
        'name' => 'MCP agent',
        'principal' => 'agent',
        'agent_name' => 'MCP client',
        'role' => 'member',
        'max_visibility' => 'internal',
        'expires_at' => $deadline->toDateString(),
    ])->assertSessionHasNoErrors()->assertRedirect(route('api-keys.index'));

    expect(ApiKey::query()->sole()->expires_at?->toIso8601String())->toBe($deadline->toIso8601String());
    $plain = $this->get(route('api-keys.index'))->viewData('page')['flash']['plain_text_api_key'];
    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []], [
        'Accept' => 'application/json, text/event-stream',
        'Authorization' => 'Bearer '.$plain,
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
    ])->assertOk()->assertJsonStructure(['result' => ['tools']]);
});

it('stores IP allowlist and rate limit from the create form', function (): void {
    $this->actingAs($this->owner)
        ->post(route('api-keys.store'), [
            'scope_type' => 'organisation', 'scope_id' => $this->organisation->id,
            'name' => 'Restricted',
            'principal' => 'me',
            'role' => 'owner',
            'max_visibility' => 'restricted',
            'expires_at' => now()->addDays(30)->toIso8601String(),
            'ip_allowlist' => ['203.0.113.4', '10.0.0.0/8'],
            'rate_limit_per_minute' => 12,
        ])
        ->assertRedirect(route('api-keys.index'));

    $key = ApiKey::query()->sole();

    expect($key->ip_allowlist)->toBe(['203.0.113.4', '10.0.0.0/8'])
        ->and($key->rate_limit_per_minute)->toBe(12);
});

it('lets the owner revoke an agent key they own, but not someone else\'s', function (): void {
    $this->actingAs($this->owner)->post(route('api-keys.store'), [
        'scope_type' => 'organisation', 'scope_id' => $this->organisation->id,
        'name' => 'Agent key', 'principal' => 'agent', 'agent_name' => 'Bot', 'role' => 'member',
        'max_visibility' => 'internal', 'expires_at' => now()->addDay()->toDateString(),
    ]);
    $key = ApiKey::query()->sole();
    $otherOwner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($otherOwner, $this->organisation, RoleEnum::Owner);

    $this->actingAs($otherOwner)->delete(route('api-keys.destroy', $key))->assertForbidden();
    $this->actingAs($this->owner)->delete(route('api-keys.destroy', $key))->assertRedirect(route('api-keys.index'));

    expect($key->refresh()->revoked_at)->not->toBeNull()
        ->and($key->revoked_by)->toBe($this->owner->id)
        ->and($key->revocation_reason)->toBe('user');
});
