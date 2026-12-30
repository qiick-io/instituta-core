<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Enums\RoleEnum as AppRoleEnum;
use App\Enums\SourceProviderEnum;
use App\Enums\SyncStatusEnum;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Jobs\SyncSourceJob;
use App\Models\Company;
use App\Models\GitCredential;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Source;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\SessionPerimeterService;
use App\Services\SourceSyncProgressService;
use App\Services\StepUp\SourceOnboardingConfirmationService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Access\StepUp\StepUpService;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Http\OutboundHttpStackData;
use Qiick\Outbound\Http\PinnedHttpClient;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Testing\FakeOutboundHttpFactory;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create(['locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $this->actingAs($this->owner);
    config(['instituta.ingest.git_allowed_hosts' => 'github.com:443,gitlab.com:443']);
    Queue::fake([SyncSourceJob::class]);
});

/** Reproduce Git protocol metadata, preserving the real access guard and credential storage. */
function fakeSourceAccessProbe(?string $validSecret = null): void
{
    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->withArgs(fn (string $host): bool => in_array($host, ['github.com', 'gitlab.com', 'api.github.com'], true))->andReturn(['8.8.8.8']);
    app()->instance(HostResolverContract::class, $resolver);
    app()->forgetInstance(RemoteUrlGuard::class);

    Process::fake(function (PendingProcess $process) use ($validSecret) {
        $command = (array) $process->command;

        return match (true) {
            in_array('help', $command, true) => Process::result(output: "http.curloptResolve\n"),
            in_array('ls-remote', $command, true) => $validSecret === null || ($process->environment['INSTITUTA_GIT_ASKPASS_PASSWORD'] ?? null) === $validSecret
                ? Process::result(output: "ref: refs/heads/docs\tHEAD\n")
                : Process::result(errorOutput: 'Repository not found', exitCode: 128),
            in_array('ls-tree', $command, true) => Process::result(output: '100644 blob '.str_repeat('a', 40)."\tinstituta.json\0"),
            in_array('-s', $command, true) => Process::result(output: "29\n"),
            in_array('blob', $command, true) => Process::result(output: '{"trust_level":"reference"}'),
            default => Process::result(),
        };
    });
}

/** @param array<string, mixed> $overrides @return array<string, mixed> */
function onboardingSourceFields(string $receipt, array $overrides = []): array
{
    return [
        'scope_type' => 'organisation',
        'scope_id' => test()->organisation->id,
        'name' => 'Team Handbook',
        'provider' => 'github',
        'remote_url' => 'https://github.com/example/team-handbook',
        'ref' => 'docs',
        'adapter' => 'instituta',
        'default_visibility' => 'internal',
        'access_receipt' => $receipt,
        'trust_level' => 'untrusted',
        'allows_personal_data' => false,
        ...$overrides,
    ];
}

it('registers the explicitly chosen product after creating a client and product in place', function (): void {
    fakeSourceAccessProbe();
    $current = Product::factory()->for(Company::factory()->for($this->organisation))->create();
    $this->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'product',
        SessionPerimeterService::SESSION_SCOPE_ID => $current->id,
    ]);
    $receipt = (string) $this->postJson(route('sources.check-access'), [
        'provider' => 'github',
        'remote_url' => 'https://github.com/example/team-handbook',
    ])->assertOk()->json('receipt');

    $client = $this->postJson(route('clients.store'), ['name' => 'Agency client', 'slug' => 'agency-client'])->assertCreated()->json('id');
    $this->postJson(route('clients.store'), ['name' => 'Duplicate', 'slug' => 'agency-client'])
        ->assertUnprocessable()->assertJsonValidationErrors('slug');
    $product = $this->postJson(route('clients.products.store', $client), ['name' => 'Product', 'slug' => 'product'])
        ->assertCreated()->json('id');

    $this->assertDatabaseHas('sources', [
        'organisation_id' => $this->organisation->id, 'company_id' => $client, 'product_id' => null, 'scope_type' => 'company', 'provider' => 'native',
    ]);
    $this->assertDatabaseHas('sources', [
        'organisation_id' => $this->organisation->id, 'company_id' => $client, 'product_id' => $product, 'scope_type' => 'product', 'provider' => 'native',
    ]);

    $this->post(route('sources.store'), onboardingSourceFields($receipt, [
        'scope_type' => 'product', 'scope_id' => $product,
    ]))->assertRedirect(route('repositories.index'))->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast', [
            'type' => 'success',
            'message' => __('sources.added_to_destination'),
        ]);
    $this->assertDatabaseHas('sources', [
        'scope_type' => 'product', 'organisation_id' => $this->organisation->id, 'company_id' => $client, 'product_id' => $product, 'provider' => 'github',
    ]);
});

it('refuses a missing or foreign destination even with a valid access check', function (): void {
    fakeSourceAccessProbe();
    $receipt = (string) $this->postJson(route('sources.check-access'), [
        'provider' => 'github',
        'remote_url' => 'https://github.com/example/team-handbook',
    ])->assertOk()->json('receipt');
    $foreign = Product::factory()->for(Company::factory()->client())->create();

    $this->post(route('sources.store'), onboardingSourceFields($receipt, ['scope_id' => null]))
        ->assertSessionHasErrors('scope_id');
    $this->post(route('sources.store'), onboardingSourceFields($receipt, ['scope_type' => 'product', 'scope_id' => $foreign->id]))
        ->assertForbidden();
    $this->assertDatabaseEmpty('sources');
    Queue::assertNothingPushed();
});

it('offers inline product creation under an own company and registers the chosen product', function (): void {
    fakeSourceAccessProbe();
    $company = Company::factory()->own()->for($this->organisation)->create(['name' => 'Qiick']);
    $this->get(route('repositories.index'))->assertInertia(fn (Assert $page) => $page
        ->where('sourceCreation.scopePicker.options.1.id', $company->id)
        ->where('sourceCreation.scopePicker.options.1.company_kind', 'own')
        ->where('sourceCreation.scopePicker.options.1.can_create_product', true));

    $receipt = (string) $this->postJson(route('sources.check-access'), [
        'provider' => 'github',
        'remote_url' => 'https://github.com/example/team-handbook',
    ])->assertOk()->json('receipt');
    $productId = $this->postJson(route('clients.products.store', $company), ['name' => 'Excubia', 'slug' => 'excubia'])
        ->assertCreated()->json('id');
    $this->post(route('sources.store'), onboardingSourceFields($receipt, ['scope_type' => 'product', 'scope_id' => $productId]))
        ->assertSessionHasNoErrors();
    $this->assertDatabaseHas('sources', ['company_id' => $company->id, 'product_id' => $productId]);
});

it('requires disclosure permission to share a company source at registration', function (): void {
    fakeSourceAccessProbe();
    $company = Company::factory()->client()->for($this->organisation)->create();
    $receipt = (string) $this->postJson(route('sources.check-access'), [
        'provider' => 'github',
        'remote_url' => 'https://github.com/example/team-handbook',
    ])->assertOk()->json('receipt');
    $payload = onboardingSourceFields($receipt, [
        'scope_type' => 'company', 'scope_id' => $company->id, 'is_shared' => true,
    ]);

    $this->post(route('sources.store'), $payload)->assertForbidden();
    $this->actingAs(grantInstanceSuperAdmin($this->owner))->post(route('sources.store'), $payload)->assertSessionHasNoErrors();
    $this->assertDatabaseHas('sources', ['company_id' => $company->id, 'is_shared' => true]);
    $this->assertDatabaseHas('activity_log', ['event' => 'source.disclosure_changed', 'causer_id' => $this->owner->id]);
});

it('keeps company owners inside their own scope even when a sibling belongs to the same organisation', function (): void {
    fakeSourceAccessProbe();
    $company = Company::factory()->client()->for($this->organisation)->create();
    $sibling = Company::factory()->client()->for($this->organisation)->create();
    $principal = Principal::factory()->create(['organisation_id' => $this->organisation->id]);
    createBrainGrant([
        'principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Company,
        'scope_id' => $company->id, 'role' => RoleEnum::Owner,
    ], isOwner: true);

    $this->actingAs($principal->user);
    $this->get(route('repositories.index'))->assertInertia(fn (Assert $page) => $page
        ->where('sourceCreation.scopePicker.options.0.id', $company->id)
        ->has('sourceCreation.scopePicker.options', 1)
        ->where('sourceCreation.scopePicker.can_create_client', false));
    $this->postJson(route('clients.store'), ['name' => 'Outside', 'slug' => 'outside'])->assertForbidden();
    $receipt = (string) $this->postJson(route('sources.check-access'), [
        'provider' => 'github',
        'remote_url' => 'https://github.com/example/team-handbook',
    ])->assertOk()->json('receipt');

    $this->post(route('sources.store'), onboardingSourceFields($receipt, ['scope_type' => 'company', 'scope_id' => $sibling->id]))
        ->assertForbidden();
    $this->assertDatabaseEmpty('sources');
});

it('offers only permitted source types and policy controls', function (): void {
    $this->get(route('explorer.index'))->assertInertia(fn (Assert $page) => $page
        ->where('sourceCreation.allowedHosts', ['github.com', 'gitlab.com'])
        ->where('sourceCreation.canRegisterLocal', false)
        ->where('sourceCreation.canManageTrust', false)
        ->where('sourceCreation.canManagePersonalData', true));

    $this->postJson(route('sources.check-access'), ['provider' => 'local', 'local_path' => '/tmp'])->assertForbidden();
    $member = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($member, $this->organisation, RoleEnum::Member);
    $this->actingAs($member)->postJson(route('sources.check-access'), [
        'provider' => 'github',
        'remote_url' => 'https://github.com/example/team-handbook',
    ])->assertForbidden();
    $this->get(route('repositories.index', ['tab' => 'connections']))->assertForbidden();
    Process::assertNothingRan();
});

it('normalizes a Git link and discovers its name, branch, format and declared ceiling', function (): void {
    fakeSourceAccessProbe();
    $this->postJson(route('sources.check-access'), [
        'provider' => 'github',
        'remote_url' => 'git@github.com:example/team-handbook.git',
    ])->assertOk()
        ->assertJsonPath('name', 'Team Handbook')
        ->assertJsonPath('location', 'https://github.com/example/team-handbook')
        ->assertJsonPath('ref', 'docs')
        ->assertJsonPath('adapter', 'instituta')
        ->assertJsonPath('declaredTrust', 'reference')
        ->assertJsonPath('connection', null);

    Process::assertRan(fn (PendingProcess $process): bool => in_array('ls-remote', (array) $process->command, true)
        && ($process->environment['GIT_CEILING_DIRECTORIES'] ?? null) === dirname((string) $process->path));
    expect(Source::query()->exists())->toBeFalse();
    Queue::assertNothingPushed();
});

it('refuses denied and unapproved links before attempting a connection', function (string $location): void {
    setIngestDenylist(['team-handbook']);
    $this->postJson(route('sources.check-access'), ['provider' => 'github', 'remote_url' => $location])
        ->assertUnprocessable()->assertJsonValidationErrors('remote_url');
    Process::assertNothingRan();
})->with([
    'https://github.com/example/team-handbook',
    'https://unapproved.example/example/team-handbook',
    'https://user:token@github.com/example/knowledge',
]);

it('checks existing connections using only the selected organisation and host', function (): void {
    $secret = 'fixture-connection-token';
    fakeSourceAccessProbe($secret);
    $unrelated = GitCredential::factory()->create(['host' => 'github.com', 'secret' => $secret]);
    $remote = ['provider' => 'github', 'remote_url' => 'https://github.com/example/team-handbook'];
    $this->postJson(route('sources.check-access'), $remote)->assertJsonPath('status', 'needs_connection');
    Process::assertNotRan(fn (PendingProcess $process): bool => ($process->environment['INSTITUTA_GIT_ASKPASS_PASSWORD'] ?? null) === $unrelated->secret);
    $connection = GitCredential::factory()->create(['organisation_id' => $this->organisation->id, 'host' => 'github.com', 'secret' => $secret]);
    $this->postJson(route('sources.check-access'), $remote)
        ->assertJsonPath('connection.id', $connection->id)
        ->assertDontSee($secret);
});

it('keeps pasted credentials permission gated, write only and encrypted after a successful check', function (): void {
    $secret = 'github_pat_fixture_read_only';
    $remote = ['provider' => 'github', 'remote_url' => 'https://github.com/example/team-handbook'];
    fakeSourceAccessProbe($secret);
    $this->postJson(route('sources.check-access'), [...$remote, 'secret' => $secret])->assertForbidden();
    assignOrganisationRole($this->owner, AppRoleEnum::Admin, $this->organisation->id);
    $this->postJson(route('sources.check-access'), [...$remote, 'secret' => 'github_pat_fixture_rejected'])
        ->assertJsonPath('status', 'not_visible')->assertDontSee('github_pat_fixture_rejected');
    expect(GitCredential::query()->exists())->toBeFalse();

    $http = FakeOutboundHttpFactory::fake([
        'api.github.com/repos/example/team-handbook' => FakeOutboundHttpFactory::make()->response([], 200, [
            'github-authentication-token-expiration' => now()->addDays(12)->toIso8601String(),
        ]),
    ]);
    app()->instance(PinnedHttpClient::class, OutboundHttpStackData::make(
        app(HostResolverContract::class),
        httpFactory: $http,
    )->client);

    $this->postJson(route('sources.check-access'), [...$remote, 'secret' => $secret])->assertJsonPath('status', 'ok')
        ->assertJsonPath('connection.name', 'github.com · example')->assertDontSee($secret);
    $connection = GitCredential::query()->sole();
    expect($connection->secret)->toBe($secret)
        ->and($connection->is_read_only)->toBeTrue()
        ->and(DB::table('source_connections')->where('id', $connection->id)->value('access_token_ciphertext'))->not->toBe($secret)
        ->and($connection->expires_at->toDateString())->toBe(now()->addDays(12)->toDateString());
    expect(Source::query()->exists())->toBeFalse();
});

it('rotates a verified token for the same host and owner without duplicating the read-only connection', function (bool $hasUnreadableToken): void {
    assignOrganisationRole($this->owner, AppRoleEnum::Admin, $this->organisation->id);
    $connectionName = 'gitlab.com · example';
    $manual = GitCredential::factory()->create([
        'organisation_id' => $this->organisation->id,
        'host' => 'gitlab.com',
        'name' => $connectionName,
        'secret' => 'fixture-manual-token',
    ]);
    $foreign = GitCredential::factory()->create([
        'host' => 'gitlab.com',
        'name' => $connectionName,
        'secret' => 'fixture-foreign-token',
        'is_read_only' => true,
    ]);
    $payload = [
        'provider' => 'git',
        'remote_url' => 'https://gitlab.com/example/team-handbook.git',
        'secret' => 'fixture-original-token',
        'expires_at' => now()->addMonth()->toDateString(),
    ];

    fakeSourceAccessProbe($payload['secret']);
    $connectionId = $this->postJson(route('sources.check-access'), $payload)
        ->assertOk()->assertJsonPath('status', 'ok')->json('connection.id');
    $source = Source::factory()->create([
        'organisation_id' => $this->organisation->id,
        'connection_id' => $connectionId,
    ]);
    if ($hasUnreadableToken) {
        DB::table('source_connections')->where('id', $connectionId)->update(['access_token_ciphertext' => 'unreadable-fixture']);
    } else {
        GitCredential::query()->findOrFail($connectionId)->update(['expires_at' => now()->subDay()]);
    }

    $replacement = [
        ...$payload,
        'remote_url' => 'https://gitlab.com/example/other.git',
        'secret' => 'fixture-replacement-token',
        'expires_at' => $hasUnreadableToken ? $payload['expires_at'] : now()->addMonths(2)->toDateString(),
    ];
    fakeSourceAccessProbe($replacement['secret']);
    $this->postJson(route('sources.check-access'), $replacement)
        ->assertOk()->assertJsonPath('connection.id', $connectionId)->assertDontSee($replacement['secret']);
    $this->postJson(route('sources.check-access'), $replacement)
        ->assertOk()->assertJsonPath('connection.id', $connectionId);

    expect(GitCredential::query()->where('organisation_id', $this->organisation->id)->where('is_read_only', true)->count())->toBe(1)
        ->and($source->refresh()->gitCredential?->secret)->toBe($replacement['secret'])
        ->and($source->gitCredential?->expires_at->toDateString())->toBe($replacement['expires_at'])
        ->and($manual->refresh()->secret)->toBe('fixture-manual-token')
        ->and($foreign->refresh()->secret)->toBe('fixture-foreign-token');
})->with(['expired credential' => [false], 'unreadable credential' => [true]]);

it('refuses a missing check, a changed location and unauthorised trust choices', function (): void {
    fakeSourceAccessProbe();
    $checked = $this->postJson(route('sources.check-access'), [
        'provider' => 'github',
        'remote_url' => 'https://github.com/example/team-handbook',
    ])->assertOk();
    $receipt = (string) $checked->json('receipt');
    $this->postJson(route('sources.store'), onboardingSourceFields('invalid'))->assertJsonValidationErrors('access_receipt');
    $this->postJson(route('sources.store'), onboardingSourceFields($receipt, ['remote_url' => 'https://github.com/example/other']))
        ->assertJsonValidationErrors('access_receipt');
    $this->postJson(route('sources.store'), onboardingSourceFields($receipt, ['trust_level' => 'reference', 'password' => 'password']))
        ->assertForbidden();
    expect(Source::query()->exists())->toBeFalse();
});

it('requires identity confirmation and the exact name before committing policy and queueing one sync', function (): void {
    assignOrganisationRole($this->owner, AppRoleEnum::Admin, $this->organisation->id);
    fakeSourceAccessProbe();
    $receipt = (string) $this->postJson(route('sources.check-access'), [
        'provider' => 'github',
        'remote_url' => 'https://github.com/example/team-handbook',
    ])->json('receipt');
    $fields = onboardingSourceFields($receipt, [
        'trust_level' => 'authoritative',
        'allows_personal_data' => true,
        'return_to' => 'dashboard',
        'source_name_confirmation' => 'Team Handbook',
    ]);

    $this->withoutAutomaticIdentityConfirmation()->postJson(route('sources.store'), $fields)
        ->assertStatus(423)->assertJsonPath('purpose', 'sources.store');
    $this->withoutAutomaticIdentityConfirmation(false);
    $this->postJson(route('sources.store'), [...$fields, 'source_name_confirmation' => 'Team handbook'])
        ->assertJsonValidationErrors('source_name_confirmation');
    expect(Source::query()->exists())->toBeFalse();
    Queue::assertNothingPushed();

    $this->post(route('sources.store'), [...$fields, 'password' => 'password'])->assertRedirect(route('dashboard'));
    $source = Source::query()->sole();
    expect($source->maximum_trust_level)->toBe(TrustLevelEnum::Authoritative)
        ->and($source->trust_level)->toBe(TrustLevelEnum::Untrusted)
        ->and($source->personal_data_consent_id)->not->toBeNull();
    Queue::assertPushed(SyncSourceJob::class, 1);
    Queue::assertPushed(SyncSourceJob::class, fn (SyncSourceJob $job): bool => $job->sourceId === $source->id && $source->refresh()->sync_status === SyncStatusEnum::Queued);
});

it('keeps sync progress scope checked and links the first indexed item the actor can read', function (): void {
    fakeSourceAccessProbe();
    $receipt = (string) $this->postJson(route('sources.check-access'), [
        'provider' => 'github',
        'remote_url' => 'https://github.com/example/team-handbook',
    ])->json('receipt');
    $this->post(route('sources.store'), onboardingSourceFields($receipt, ['return_to' => 'graph']))
        ->assertRedirect(route('graph'));
    $source = Source::query()->sole();
    $this->get(route('graph'))->assertInertia(fn (Assert $page) => $page->where('firstSync.status', 'queued'));
    $source->update(['sync_status' => SyncStatusEnum::Syncing]);
    app(SourceSyncProgressService::class)->record($source, 4, 12);
    $this->get(route('graph'))->assertInertia(fn (Assert $page) => $page
        ->where('firstSync.indexed', 4)->where('firstSync.total', 12));
    $item = Item::factory()->create(['organisation_id' => $this->organisation->id, 'source_id' => $source->id]);
    $source->update(['sync_status' => SyncStatusEnum::Ok]);
    $this->get(route('graph'))->assertInertia(fn (Assert $page) => $page
        ->where('firstSync.itemCount', 1)->where('firstSync.firstItem', $item->stable_key));
});

it('uses the checked default branch when the review leaves Branch or tag empty', function (): void {
    fakeSourceAccessProbe();
    $receipt = (string) $this->postJson(route('sources.check-access'), [
        'provider' => 'github',
        'remote_url' => 'https://github.com/example/team-handbook',
    ])->assertOk()->assertJsonPath('ref', 'docs')->json('receipt');

    $this->post(route('sources.store'), onboardingSourceFields($receipt, ['ref' => '']))
        ->assertRedirect(route('repositories.index'))
        ->assertSessionHasNoErrors();

    expect(Source::query()->sole()->ref)->toBe('docs');
});

it('re-probes a private path with the checked branch and bound credential', function (): void {
    $secret = 'fixture-read-only-credential';
    $remote = [
        'provider' => 'github',
        'remote_url' => 'https://github.com/example/private-handbook',
    ];
    fakeSourceAccessProbe($secret);
    $connection = GitCredential::factory()->create([
        'organisation_id' => $this->organisation->id,
        'host' => 'github.com',
        'secret' => $secret,
    ]);
    $checked = $this->postJson(route('sources.check-access'), $remote)
        ->assertOk()
        ->assertJsonPath('connection.id', $connection->id);
    $receipt = (string) $checked->json('receipt');
    $credentialId = (string) $checked->json('connection.id');

    $seenRef = null;
    $seenPassword = null;
    Process::fake(function (PendingProcess $process) use (&$seenRef, &$seenPassword, $secret) {
        $command = (array) $process->command;

        if (in_array('help', $command, true)) {
            return Process::result(output: "http.curloptResolve\n");
        }

        if (in_array('fetch', $command, true) || in_array('ls-remote', $command, true)) {
            $seenPassword = $process->environment['INSTITUTA_GIT_ASKPASS_PASSWORD'] ?? null;

            foreach ($command as $part) {
                if (is_string($part) && $part === 'docs') {
                    $seenRef = $part;
                }
            }
        }

        return match (true) {
            in_array('ls-remote', $command, true) => $seenPassword === $secret
                ? Process::result(output: "ref: refs/heads/docs\tHEAD\n")
                : Process::result(errorOutput: 'Repository not found', exitCode: 128),
            in_array('fetch', $command, true) => $seenPassword === $secret
                ? Process::result()
                : Process::result(errorOutput: 'Repository not found', exitCode: 128),
            in_array('-t', $command, true) => Process::result(output: "tree\n"),
            in_array('ls-tree', $command, true) => Process::result(output: '100644 blob '.str_repeat('a', 40)."\tinstituta.json\0"),
            in_array('-s', $command, true) => Process::result(output: "29\n"),
            in_array('blob', $command, true) => Process::result(output: '{"trust_level":"reference"}'),
            default => Process::result(),
        };
    });

    $this->post(route('sources.store'), onboardingSourceFields($receipt, [
        'ref' => '',
        'path' => 'policies',
        'remote_url' => 'https://github.com/example/private-handbook',
        'git_credential_id' => $credentialId,
    ]))->assertRedirect(route('repositories.index'))->assertSessionHasNoErrors();

    expect($seenRef)->toBe('docs')
        ->and($seenPassword)->toBe($secret)
        ->and(Source::query()->sole()->ref)->toBe('docs')
        ->and(Source::query()->sole()->path)->toBe('policies');

    $other = GitCredential::factory()->create([
        'organisation_id' => $this->organisation->id,
        'host' => 'github.com',
        'secret' => 'other-secret',
    ]);

    $this->post(route('sources.store'), onboardingSourceFields($receipt, [
        'ref' => '',
        'path' => 'policies',
        'remote_url' => 'https://github.com/example/private-handbook',
        'git_credential_id' => (string) $other->id,
    ]))->assertSessionHasErrors('access_receipt');
});
it('reconnects only the source covered by the access check and preserves its other settings', function (SourceProviderEnum $provider): void {
    $secret = 'fixture-read-only-credential';
    fakeSourceAccessProbe($secret);
    $connection = GitCredential::factory()->create(['organisation_id' => $this->organisation->id, 'host' => 'github.com', 'secret' => $secret]);
    $source = Source::factory()->github()->create([
        'organisation_id' => $this->organisation->id,
        'provider' => $provider,
        'remote_url' => 'https://github.com/example/team-handbook.git',
        'path' => 'policies',
        'maximum_trust_level' => TrustLevelEnum::Reference,
        'sync_status' => SyncStatusEnum::Failed,
    ]);
    $other = Source::factory()->github()->create([
        'organisation_id' => $this->organisation->id,
        'provider' => $provider,
        'remote_url' => 'https://github.com/example/other',
    ]);
    $checked = $this->postJson(route('sources.check-access'), [
        'provider' => $provider->value,
        'remote_url' => $source->remote_url,
    ])->assertOk()->assertJsonPath('connection.id', $connection->id);
    $replacement = ['access_receipt' => $checked->json('receipt'), 'git_credential_id' => $connection->id];

    $this->postJson(route('sources.reconnect', $other), $replacement)->assertJsonValidationErrors('access_receipt');
    $this->post(route('sources.reconnect', $source), $replacement)->assertRedirect(route('repositories.index'));
    expect($source->refresh()->connection_id)->toBe($connection->id)
        ->and($source->maximum_trust_level)->toBe(TrustLevelEnum::Reference)
        ->and($source->path)->toBe('policies')
        ->and($source->sync_status)->toBe(SyncStatusEnum::Queued);
    Queue::assertPushed(SyncSourceJob::class, 1);
})->with([SourceProviderEnum::Github, SourceProviderEnum::Git]);

it('asks once for the whole flow of adding a private repository, and for nothing beyond it', function (): void {
    assignOrganisationRole($this->owner, AppRoleEnum::Admin, $this->organisation->id);
    $secret = 'fixture-private-token';
    fakeSourceAccessProbe($secret);
    $check = ['provider' => 'git', 'remote_url' => 'https://gitlab.com/example/team-handbook.git', 'secret' => $secret];
    $dated = [...$check, 'expires_at' => now()->addMonth()->toDateString()];
    $this->freezeSecond();
    $this->withoutAutomaticIdentityConfirmation();

    // The first step that carries the token is confirmed.
    $context = $this->postJson(route('sources.check-access'), $check)->assertStatus(423)->json('context');
    $proof = [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($context)['proof']];
    $this->postJson(route('sources.check-access'), $check, $proof)->assertOk()->assertJsonPath('status', 'needs_expiry');

    // The same proof covers the expiry step, which saves the credential, and binding it to the new source.
    $checked = $this->postJson(route('sources.check-access'), $dated)->assertOk()->assertJsonPath('status', 'ok');
    $connection = GitCredential::query()->sole();
    $source = onboardingSourceFields($checked->json('receipt'), [
        'provider' => 'git', 'remote_url' => $check['remote_url'], 'git_credential_id' => $connection->id,
    ]);

    // It covers nothing else: another token, another repository, another credential, a trust raise.
    $this->postJson(route('sources.check-access'), [...$dated, 'secret' => 'fixture-another-token'])->assertStatus(423);
    $this->postJson(route('sources.check-access'), [...$dated, 'remote_url' => 'https://gitlab.com/example/other.git'])->assertStatus(423);
    $other = GitCredential::factory()->create(['organisation_id' => $this->organisation->id, 'host' => 'gitlab.com']);
    $this->postJson(route('sources.store'), [...$source, 'git_credential_id' => $other->id])->assertStatus(423);
    $this->postJson(route('sources.store'), [...$source, 'trust_level' => 'reference'])->assertStatus(423);
    $this->putJson(route('integrations.git-credentials.update', $connection), ['name' => 'Renamed'])->assertStatus(423);

    $this->post(route('sources.store'), $source)->assertSessionHasNoErrors()->assertRedirect();
    expect(Source::query()->sole()->connection_id)->toBe($connection->id);

    // Binding the credential was covered once.
    $this->postJson(route('sources.store'), [...$source, 'name' => 'Second', 'remote_url' => 'https://gitlab.com/example/second.git'])->assertStatus(423);
});

it('ends the private repository confirmation with the browser, the person and the window', function (string $change): void {
    assignOrganisationRole($this->owner, AppRoleEnum::Admin, $this->organisation->id);
    $secret = 'fixture-private-token';
    fakeSourceAccessProbe($secret);
    $check = ['provider' => 'git', 'remote_url' => 'https://gitlab.com/example/team-handbook.git', 'secret' => $secret];
    $this->freezeSecond();
    $this->withoutAutomaticIdentityConfirmation();
    $context = $this->postJson(route('sources.check-access'), $check)->assertStatus(423)->json('context');
    $this->postJson(route('sources.check-access'), $check, [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($context)['proof']])->assertOk();
    $this->postJson(route('sources.check-access'), $check)->assertOk();

    if ($change === 'window') {
        $this->travel(StepUpService::FRESHNESS)->seconds();
    } elseif ($change === 'browser') {
        $this->app['session.store']->setId(null);
        $this->actingAs($this->owner);
    } else {
        $other = User::factory()->create();
        app(GrantOrganisationAccessAction::class)->execute($other, $this->organisation, RoleEnum::Owner);
        $this->actingAs(assignOrganisationRole($other, AppRoleEnum::Admin, $this->organisation->id));
    }

    $this->postJson(route('sources.check-access'), $check)->assertStatus(423);
})->with(['window', 'browser', 'person']);

it('does not count identity confirmation challenges against the access check budget', function (): void {
    assignOrganisationRole($this->owner, AppRoleEnum::Admin, $this->organisation->id);
    fakeSourceAccessProbe();
    $this->withoutAutomaticIdentityConfirmation();
    $remote = ['provider' => 'github', 'remote_url' => 'https://github.com/example/team-handbook'];

    foreach (range(1, AppServiceProvider::SOURCE_ACCESS_CHECKS_PER_MINUTE + 1) as $ignored) {
        $this->postJson(route('sources.check-access'), [...$remote, 'secret' => 'github_pat_fixture_token'])->assertStatus(423);
    }

    foreach (range(1, AppServiceProvider::SOURCE_ACCESS_CHECKS_PER_MINUTE) as $ignored) {
        $this->postJson(route('sources.check-access'), $remote)->assertOk();
    }
    $this->postJson(route('sources.check-access'), $remote)->assertTooManyRequests();
});

it('gives the binding allowance of a private repository to one of two simultaneous requests', function (): void {
    assignOrganisationRole($this->owner, AppRoleEnum::Admin, $this->organisation->id);
    $secret = 'fixture-private-token';
    fakeSourceAccessProbe($secret);
    $check = ['provider' => 'git', 'remote_url' => 'https://gitlab.com/example/team-handbook.git', 'secret' => $secret, 'expires_at' => now()->addMonth()->toDateString()];
    $this->withoutAutomaticIdentityConfirmation();
    $context = $this->postJson(route('sources.check-access'), $check)->assertStatus(423)->json('context');
    $checked = $this->postJson(route('sources.check-access'), $check, [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($context)['proof']])
        ->assertOk()->assertJsonPath('status', 'ok');
    $source = onboardingSourceFields($checked->json('receipt'), [
        'provider' => 'git', 'remote_url' => $check['remote_url'], 'git_credential_id' => GitCredential::query()->sole()->id,
    ]);

    // Two requests of the same browser reach the allowance before either has finished.
    $inFlight = fn (): Request => tap(Request::create(route('sources.store'), 'POST', $source), function (Request $request): void {
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn () => $this->owner);
        $request->setRouteResolver(fn () => Route::getRoutes()->getByName('sources.store'));
    });
    $allowance = app(SourceOnboardingConfirmationService::class);
    $first = $inFlight();
    expect($allowance->coversBinding($first, $this->owner))->toBeTrue()
        ->and($allowance->claimBinding($first, $this->owner))->toBeTrue()
        ->and($allowance->claimBinding($inFlight(), $this->owner))->toBeFalse();

    // While the first is running, any other is challenged.
    $this->postJson(route('sources.store'), $source)->assertStatus(423);
    expect(Source::query()->exists())->toBeFalse();

    // A rejected draft bound nothing and gives the cover back. A stored source ends it.
    $allowance->publish($first, $this->owner, response()->json([], 422), null);
    $this->post(route('sources.store'), $source)->assertSessionHasNoErrors()->assertRedirect();
    expect(Source::query()->count())->toBe(1);

    // A request that saw the cover before the other one used it fails closed when it comes to claim.
    expect($allowance->claimBinding($inFlight(), $this->owner))->toBeFalse();
    $this->postJson(route('sources.store'), $source)->assertStatus(423);
});

it('binds the private repository confirmation to one repository, its original window and the account’s credentials', function (string $case): void {
    assignOrganisationRole($this->owner, AppRoleEnum::Admin, $this->organisation->id);
    $secret = 'fixture-private-token';
    fakeSourceAccessProbe($secret);
    $check = ['provider' => 'git', 'remote_url' => 'https://gitlab.com/example/team-handbook.git', 'secret' => $secret];
    $dated = [...$check, 'expires_at' => now()->addMonth()->toDateString()];
    $this->freezeSecond();
    $this->withoutAutomaticIdentityConfirmation();
    $confirm = function (array $payload): TestResponse {
        $context = $this->postJson(route('sources.check-access'), $payload)->assertStatus(423)->json('context');

        return $this->postJson(route('sources.check-access'), $payload, [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($context)['proof']]);
    };

    if ($case === 'rejected token') {
        // A check that did not succeed publishes nothing.
        $confirm([...$check, 'secret' => 'fixture-rejected-token'])->assertOk()->assertJsonPath('status', 'not_visible');
        $this->postJson(route('sources.check-access'), [...$check, 'secret' => 'fixture-rejected-token'])->assertStatus(423);

        return;
    }

    $confirm($check)->assertOk()->assertJsonPath('status', 'needs_expiry');

    if ($case === 'changed credentials') {
        $this->owner->forceFill(['password' => 'another-long-password-for-the-account'])->save();
        $this->postJson(route('sources.check-access'), $dated)->assertStatus(423);

        return;
    }

    if ($case === 'other perimeter') {
        $company = Company::factory()->client()->for($this->organisation)->create();
        $this->post(route('scope.update'), ['scope_type' => 'company', 'scope_id' => $company->id])->assertRedirect();
        $this->postJson(route('sources.check-access'), $dated)->assertStatus(423);

        return;
    }

    if ($case === 'other provider or username') {
        $this->postJson(route('sources.check-access'), [...$dated, 'username' => 'someone'])->assertStatus(423);
        $this->postJson(route('sources.check-access'), [...$dated, 'provider' => 'github', 'remote_url' => 'https://github.com/example/team-handbook'])->assertStatus(423);

        return;
    }

    // The later step does not start a new window: the cover ends with the original confirmation.
    $this->travel(StepUpService::FRESHNESS - 60)->seconds();
    $checked = $this->postJson(route('sources.check-access'), $dated)->assertOk()->assertJsonPath('status', 'ok');
    $connection = GitCredential::query()->sole();
    $source = onboardingSourceFields($checked->json('receipt'), ['provider' => 'git', 'remote_url' => $check['remote_url'], 'git_credential_id' => $connection->id]);

    if ($case === 'original window') {
        $this->travel(60)->seconds();
        $this->postJson(route('sources.store'), $source)->assertStatus(423);

        return;
    }

    // Another repository that reads with the same credential is another flow, also with a receipt of its own.
    fakeSourceAccessProbe($secret);
    $other = ['provider' => 'git', 'remote_url' => 'https://gitlab.com/example/other.git'];
    $otherReceipt = $this->postJson(route('sources.check-access'), $other)->assertOk()->json('receipt');
    $this->postJson(route('sources.store'), [...onboardingSourceFields((string) $otherReceipt, $other), 'name' => 'Other', 'git_credential_id' => $connection->id])
        ->assertStatus(423);

    // A repeated check after the source is added does not hand the used cover out again.
    $this->post(route('sources.store'), $source)->assertSessionHasNoErrors()->assertRedirect();
    $this->postJson(route('sources.check-access'), $dated)->assertOk();
    $this->postJson(route('sources.store'), [...$source, 'name' => 'Again'])->assertStatus(423);
})->with(['rejected token', 'changed credentials', 'other perimeter', 'other provider or username', 'original window', 'one repository']);

it('keeps the confirmation of one Git repository from covering another that differs in case or suffix', function (): void {
    assignOrganisationRole($this->owner, AppRoleEnum::Admin, $this->organisation->id);
    $secret = 'fixture-private-token';
    fakeSourceAccessProbe($secret);
    $check = ['provider' => 'git', 'remote_url' => 'https://gitlab.com/example/team-handbook', 'secret' => $secret];
    $this->withoutAutomaticIdentityConfirmation();
    $context = $this->postJson(route('sources.check-access'), $check)->assertStatus(423)->json('context');
    $this->postJson(route('sources.check-access'), $check, [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($context)['proof']])->assertOk();

    // The same repository, as the receipt spells it, is covered.
    $this->postJson(route('sources.check-access'), [...$check, 'remote_url' => 'https://gitlab.com/example/team-handbook/'])->assertOk();

    // A generic Git host keeps case and the .git suffix: these are other repositories.
    $this->postJson(route('sources.check-access'), [...$check, 'remote_url' => 'https://gitlab.com/example/Team-Handbook'])->assertStatus(423);
    $this->postJson(route('sources.check-access'), [...$check, 'remote_url' => 'https://gitlab.com/example/team-handbook.git'])->assertStatus(423);
});

it('refuses a covered onboarding step from a browser whose session row is gone', function (): void {
    assignOrganisationRole($this->owner, AppRoleEnum::Admin, $this->organisation->id);
    config(['session.driver' => 'database']);
    $this->app->make('session')->forgetDrivers();
    $this->actingAs($this->owner);
    $secret = 'fixture-private-token';
    fakeSourceAccessProbe($secret);
    $check = ['provider' => 'git', 'remote_url' => 'https://gitlab.com/example/team-handbook.git', 'secret' => $secret];
    $this->withoutAutomaticIdentityConfirmation();
    $context = $this->postJson(route('sources.check-access'), $check)->assertStatus(423)->json('context');
    $this->postJson(route('sources.check-access'), $check, [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($context)['proof']])->assertOk();
    $this->postJson(route('sources.check-access'), $check)->assertOk();

    // Another browser signed this one out: the cover of its earlier proof no longer carries it.
    DB::table('sessions')->where('user_id', $this->owner->id)->delete();

    $this->postJson(route('sources.check-access'), [...$check, 'expires_at' => now()->addMonth()->toDateString()])->assertForbidden();
    expect(GitCredential::query()->exists())->toBeFalse();
});

it('reads the private repository cover again once the covered step holds the account lock', function (string $change): void {
    assignOrganisationRole($this->owner, AppRoleEnum::Admin, $this->organisation->id);
    $secret = 'fixture-private-token';
    fakeSourceAccessProbe($secret);
    $check = ['provider' => 'git', 'remote_url' => 'https://gitlab.com/example/team-handbook.git', 'secret' => $secret];
    $this->freezeSecond();
    $this->withoutAutomaticIdentityConfirmation();
    $context = $this->postJson(route('sources.check-access'), $check)->assertStatus(423)->json('context');
    $this->postJson(route('sources.check-access'), $check, [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($context)['proof']])->assertOk();

    // What happens while the next step waits for the account lock: it is applied when the lock is taken.
    $hasWaited = false;
    DB::listen(function (QueryExecuted $query) use (&$hasWaited, $change): void {
        if ($hasWaited || ! str_contains($query->sql, 'access_step_up_states')) {
            return;
        }
        $hasWaited = true;
        $change === 'factor change'
            ? User::query()->whereKey($this->owner->id)->update(['password' => 'another-stored-password-hash'])
            : $this->travel(StepUpService::FRESHNESS)->seconds();
    });

    $this->postJson(route('sources.check-access'), [...$check, 'expires_at' => now()->addMonth()->toDateString()])->assertStatus(423);
    expect($hasWaited)->toBeTrue()->and(GitCredential::query()->exists())->toBeFalse();
})->with(['factor change', 'expiry']);
