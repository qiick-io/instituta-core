<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\RegisterSourceAction;
use App\Actions\UpdateSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Brain\Exceptions\DenylistHitException;
use App\Data\SourceFormData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\RoleEnum as ApplicationRoleEnum;
use App\Enums\SyncStatusEnum;
use App\Exceptions\ApiKeyScopeException;
use App\Exceptions\ContractException;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Jobs\SyncSourceJob;
use App\Models\ApiKey;
use App\Models\GitCredential;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\SourcePolicyRequest;
use App\Models\User;
use App\Services\BrainRequestScopeService;
use App\Services\Mcp\McpSourceManagementService;
use App\Services\SourceSyncService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Mcp\Enums\ProtocolVersion;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\McpOutputSchemaAssertions;

beforeEach(function (): void {
    config(['instituta.mcp.enabled' => true]);
    Queue::fake();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create();
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    assignOrganisationRole($this->owner, ApplicationRoleEnum::Admin, $this->organisation->id);
    $this->source = Source::factory()->github()->shared()->create(['organisation_id' => $this->organisation->id, 'name' => 'Handbook']);
    $this->connection = GitCredential::factory()->create(['organisation_id' => $this->organisation->id, 'name' => 'GitHub read']);
});

/** @param list<string> $scopes */
/** @param list<string> $pathPrefixes */
function sourceKey(User $creator, array $scopes, RoleEnum $role = RoleEnum::Owner, array $pathPrefixes = []): string
{
    $principal = $creator->principals()->firstOrFail();

    return app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'source agent',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $principal->organisation_id,
        role: $role,
        maxVisibility: VisibilityEnum::Internal,
        scopes: $scopes,
        expiresAt: now()->addDay(),
        createdBy: $creator,
        pathPrefixes: $pathPrefixes,
    )['plain'];
}

/** @param array<string, mixed> $parameters */
function sourceMcp(string $plain, string $method, array $parameters = []): TestResponse
{
    return test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $parameters], [
        'Authorization' => 'Bearer '.$plain,
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
    ]);
}

/** @param array<string, mixed> $arguments */
function sourceTool(string $plain, string $tool, array $arguments = []): TestResponse
{
    return sourceMcp($plain, 'tools/call', ['name' => $tool, 'arguments' => $arguments])->assertOk();
}

function sourceToolError(TestResponse $response): string
{
    expect($response->json('result.isError'))->toBeTrue();

    return (string) $response->json('result.content.0.text');
}

it('hides source tools from keys without the scope and refuses their calls', function (): void {
    $brainOnly = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value]);
    $reader = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesRead->value]);

    $names = fn (string $plain): array => array_column(sourceMcp($plain, 'tools/list')->json('result.tools'), 'name');
    expect($names($brainOnly))->not->toContain('instituta_sources')
        ->and($names($reader))->toContain('instituta_sources')->not->toContain('instituta_source_update')
        ->and($names(sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value])))
        ->toContain('instituta_source_update')->not->toContain('instituta_source_add');

    expect(sourceToolError(sourceTool($brainOnly, 'instituta_sources')))->toStartWith('[ability_missing]')
        ->and(sourceToolError(sourceTool($reader, 'instituta_source_sync', ['source_id' => $this->source->id])))->toStartWith('[ability_missing]');
    Queue::assertNothingPushed();
});

it('lists an allowlisted status view without locations, reports or secrets', function (): void {
    $this->source->forceFill([
        'remote_url' => 'https://github.com/acme/handbook-private-name',
        'path' => 'secret-folder',
        'sync_status' => SyncStatusEnum::Failed,
        'last_sync_report' => [
            'reason' => 'sync_failed', 'message' => 'Denied token acme-secret in /srv/checkout', 'read_path' => '/srv/checkout',
            'items_upserted' => 3, 'sections_upserted' => 7, 'skipped' => [['path' => 'people/salaries.md']], 'issues' => [],
            Source::DECLARED_TRUST_REPORT_KEY => TrustLevelEnum::Reference->value,
        ],
    ])->save();
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesRead->value]);

    $schemas = McpOutputSchemaAssertions::fromDiscovery(sourceMcp($plain, 'tools/list'));
    $response = sourceTool($plain, 'instituta_sources');
    $schemas->assertOutput('instituta_sources', $response);
    $result = $response->json('result.structuredContent');
    $encoded = json_encode($result);

    expect($result['sources'][0])->toMatchArray(['id' => $this->source->id, 'host' => 'github.com', 'sync_status' => 'failed'])
        ->and($result['sources'][0]['last_sync']['reason'])->toBe('sync_failed')
        ->and($result['sources'][0]['declared_trust_level'])->toBe('reference')
        ->and($result['connections'][0])->toBe([
            'id' => $this->connection->id, 'host' => 'github.com', 'kind' => 'github_fine_grained',
            'is_read_only' => (bool) $this->connection->is_read_only, 'expires_at' => $this->connection->expires_at->toIso8601String(),
        ]);
    // Names are free text a person typed in the UI, so they stay there too.
    foreach (['Handbook', 'GitHub read', 'handbook-private-name', 'secret-folder', '/srv/checkout', 'acme-secret', 'salaries', $this->connection->secret, 'secret_hint'] as $hidden) {
        expect($encoded)->not->toContain($hidden);
    }

    $this->source->forceFill(['remote_url' => 'https://github.com:invalid/repo'])->save();
    $legacy = sourceTool($plain, 'instituta_sources', ['source_id' => $this->source->id])
        ->assertJsonPath('result.structuredContent.sources.0.host', null);
    $schemas->assertOutput('instituta_sources', $legacy);
});

it('refuses when the key creator lost the owner role or another organisation owns the source', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    $foreign = Source::factory()->github()->shared()->create();

    expect(sourceToolError(sourceTool($plain, 'instituta_source_sync', ['source_id' => $foreign->id])))->toStartWith('[not_found]');

    app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Member);

    expect(sourceToolError(sourceTool($plain, 'instituta_source_sync', ['source_id' => $this->source->id])))->toStartWith('[forbidden]');
    Queue::assertNothingPushed();
});

it('refuses sources:write on keys that are not owners', function (): void {
    expect(fn () => sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value], RoleEnum::Member))
        ->toThrow(ApiKeyScopeException::class);
});

it('refuses source writes from a key limited to some folders', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value], pathPrefixes: ['docs']);

    expect(sourceToolError(sourceTool($plain, 'instituta_source_sync', ['source_id' => $this->source->id])))->toStartWith('[forbidden]')
        ->and(sourceToolError(sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, 'sync_interval_minutes' => 60])))->toStartWith('[forbidden]')
        ->and($this->source->refresh()->default_visibility)->toBe(VisibilityEnum::Internal);
    Queue::assertNothingPushed();
});

it('refuses free text and secrets without echoing them', function (array $arguments): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);

    $message = sourceToolError(sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, ...$arguments]));

    expect($message)->toStartWith('[validation_failed]');
    foreach ($arguments as $name => $value) {
        expect($message)->not->toContain((string) $value)->not->toContain('ghp_');
    }
    expect($this->source->refresh()->name)->toBe('Handbook');
})->with([
    'secret argument' => [['ghp_token_value' => 'x']],
    'free-text name' => [['name' => 'Renamed']],
    'token as an enum value' => [['default_visibility' => 'ghp_'.str_repeat('a1B2', 9)]],
    'folder' => [['path' => '../elsewhere']],
]);

it('refuses source moves, visibility and sharing changes even for an unrestricted owner key', function (array $change): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);

    expect(sourceToolError(sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, ...$change])))
        ->toStartWith('[validation_failed]')
        ->and($this->source->refresh()->default_visibility)->toBe(VisibilityEnum::Internal)
        ->and($this->source->scope_type)->toBe(ScopeTypeEnum::Organisation)
        ->and($this->source->is_shared)->toBeTrue();
})->with([
    'visibility' => [['default_visibility' => 'public']],
    'sharing' => [['is_shared' => false]],
    'scope' => [['scope_type' => 'company', 'scope_id' => '018c88a5-d02b-7980-a150-79448be323c8']],
]);

it('records trust raises as requests that a person confirms once, for the same configuration only', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);

    $result = sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, 'trust_level' => 'reference'])->json('result.structuredContent');
    $requestId = $result['source']['pending_requests'][0]['id'];

    expect($result['pending_confirmation'])->toBe(['trust'])
        ->and($result['source']['pending_requests'][0])->toMatchArray(['kind' => 'trust', 'trust_level' => 'reference'])
        ->and($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted)
        ->and(Activity::query()->where('event', 'source.policy_requested')->sole()->properties['policy_request_id'])->toBe($requestId);
    $this->withoutVite()->actingAs($this->owner)->get(route('repositories.index', ['edit' => $this->source->id]))
        ->assertInertia(fn (Assert $page) => $page->where('sources.0.trust_request.id', $requestId));

    $this->patch(route('repositories.trust.update', $this->source), [
        'trust_level' => 'reference', 'trust_configuration' => $this->source->trustConfigurationFingerprint(),
        'confirmed' => true, 'password' => 'password', 'policy_request_id' => $requestId,
    ])->assertSessionHasNoErrors();

    expect($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Reference)
        ->and(SourcePolicyRequest::query()->count())->toBe(0)
        ->and(Activity::query()->where('event', 'source.trust_changed')->latest('id')->first()->properties['policy_request_id'])->toBe($requestId);
});

it('makes a request stale when the source configuration changes or the key is revoked', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    $listRequests = fn (): array => sourceTool($plain, 'instituta_sources', ['source_id' => $this->source->id])->json('result.structuredContent.sources.0.pending_requests');

    sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, 'allows_personal_data' => true]);
    $this->source->forceFill(['ref' => 'other-branch'])->save();
    expect($listRequests())->toBe([]);

    $this->source->forceFill(['ref' => 'main'])->save();
    app(UpdateSourceAction::class)->execute($this->source->refresh(), SourceFormData::fromValidated([
        'name' => 'Handbook', 'provider' => 'github', 'remote_url' => $this->source->remote_url, 'ref' => 'release',
        'adapter' => $this->source->adapter->value, 'default_visibility' => 'internal', 'is_shared' => true,
    ]));
    expect(SourcePolicyRequest::query()->count())->toBe(0);

    sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, 'trust_level' => 'reference']);
    ApiKey::query()->update(['revoked_at' => now()]);
    $request = SourcePolicyRequest::query()->with('apiKey')->sole();
    expect($request->isEligibleFor($this->source->refresh()))->toBeFalse();
});

it('lowers trust directly only for a creator with the trust permission', function (): void {
    $this->source->forceFill(['maximum_trust_level' => TrustLevelEnum::Reference])->save();
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);

    sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, 'trust_level' => 'untrusted']);
    expect($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted);

    $this->source->forceFill(['maximum_trust_level' => TrustLevelEnum::Reference, 'sync_interval_minutes' => 60])->save();
    $ownerWithoutTrust = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($ownerWithoutTrust, $this->organisation, RoleEnum::Owner);
    assignOrganisationRole($ownerWithoutTrust, ApplicationRoleEnum::Reader, $this->organisation->id);
    $plain = sourceKey($ownerWithoutTrust, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);

    expect(sourceToolError(sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, 'sync_interval_minutes' => 0, 'trust_level' => 'untrusted'])))
        ->toStartWith('[forbidden]')
        ->and($this->source->refresh()->sync_interval_minutes)->toBe(60);
});

it('rolls a source update back if its success audit cannot be stored', function (): void {
    $this->source->update(['sync_interval_minutes' => 60]);
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    Exceptions::fake();
    $connection = DB::connection();
    $activityInsert = 'insert into '.$connection->getQueryGrammar()->wrapTable((new Activity)->getTable());
    $shouldFail = true;
    $connection->beforeExecuting(static function (string $query, array $bindings) use ($activityInsert, &$shouldFail): void {
        if ($shouldFail && str_starts_with($query, $activityInsert) && in_array('source.mcp_call', $bindings, true)) {
            $shouldFail = false;

            throw new PDOException('The source call audit was unavailable.');
        }
    });

    sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, 'sync_interval_minutes' => 30])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', '[request_failed] The MCP database request failed.');

    expect($this->source->refresh()->sync_interval_minutes)->toBe(60)
        ->and(Activity::query()->where('event', 'source.mcp_call')->sole()->properties->get('outcome'))->toBe('error');
    Exceptions::assertReported(PDOException::class);
});

it('requires a durable audit before dispatching an MCP source sync and releases the lock on failure', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    Exceptions::fake();
    $connection = DB::connection();
    $activityInsert = 'insert into '.$connection->getQueryGrammar()->wrapTable((new Activity)->getTable());
    $shouldFail = true;
    $connection->beforeExecuting(static function (string $query, array $bindings) use ($activityInsert, &$shouldFail): void {
        if ($shouldFail && str_starts_with($query, $activityInsert) && in_array('source.mcp_call', $bindings, true)) {
            $shouldFail = false;

            throw new PDOException('The source call audit was unavailable.');
        }
    });

    $sync = fn (): TestResponse => sourceTool($plain, 'instituta_source_sync', ['source_id' => $this->source->id]);
    $sync()->assertJsonPath('result.isError', true);
    Queue::assertNothingPushed();
    expect($this->source->refresh()->sync_status)->toBe(SyncStatusEnum::Idle);

    $sync()->assertJsonPath('result.structuredContent.sync', 'requested');
    Queue::assertPushed(SyncSourceJob::class, 1);
    $sync()->assertJsonPath('result.structuredContent.sync', 'coalesced');
    expect(Activity::query()->where('event', 'source.mcp_call')->orderBy('id')->get()->pluck('properties.sync')->all())
        ->toBe(['failed', 'requested', 'coalesced']);
});

it('caps source writes per key and audits every call with its outcome', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);

    sourceTool($plain, 'instituta_source_sync', ['source_id' => Source::factory()->create()->id]);
    for ($call = 0; $call < 9; $call++) {
        sourceTool($plain, 'instituta_source_sync', ['source_id' => $this->source->id]);
    }

    expect(sourceToolError(sourceTool($plain, 'instituta_source_sync', ['source_id' => $this->source->id])))->toStartWith('[rate_limited]');

    $calls = Activity::query()->where('event', 'source.mcp_call')->orderBy('id')->get();
    expect($calls)->toHaveCount(11)
        ->and($calls->pluck('properties.outcome')->unique()->values()->all())->toBe(['not_found', 'ok', 'rate_limited'])
        ->and($calls[1]->properties['sync'])->toBe('requested')
        ->and($calls[2]->properties['sync'])->toBe('coalesced')
        ->and($calls[1]->properties['source_id'])->toBe($this->source->id)
        ->and((int) $calls[1]->causer_id)->toBe($this->owner->id)
        ->and($calls[1]->properties['api_key_id'])->toBe(ApiKey::query()->value('id'));
});

it('refuses a denied repository at registration and fetch even when its path is encoded', function (): void {
    setIngestDenylist(['secret-repo']);
    Process::fake();
    Http::fake();
    $form = SourceFormData::fromValidated([
        'name' => 'Ops', 'provider' => 'git', 'remote_url' => 'https://github.com/acme/%73ecret-repo',
        'adapter' => 'markdown', 'default_visibility' => 'internal',
    ]);
    $perimeter = app(BrainRequestScopeService::class)->forScope($this->principal, ScopeTypeEnum::Organisation, $this->organisation->id);

    expect(fn () => app(RegisterSourceAction::class)->execute($perimeter, $form))->toThrow(DenylistHitException::class)
        ->and(fn () => app(RegisterSourceAction::class)->execute($perimeter, SourceFormData::fromValidated([
            'name' => 'Ops', 'provider' => 'github', 'remote_url' => 'https://github.com/acme/ops/../other',
            'adapter' => 'markdown', 'default_visibility' => 'internal',
        ])))->toThrow(InvalidArgumentException::class)
        ->and(Source::query()->count())->toBe(1);

    $this->source->forceFill(['remote_url' => 'https://github.com/acme/%2573ecret-repo'])->save();
    app(SourceSyncService::class)->sync($this->source->refresh());

    expect($this->source->refresh()->sync_status)->toBe(SyncStatusEnum::Failed)
        ->and($this->source->last_sync_report['reason'])->toBe('denylist_hit');
    Process::assertNothingRan();
    Http::assertNothingSent();
    Queue::assertNotPushed(SyncSourceJob::class);
});

it('runs the whole source flow over MCP', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value, ApiKeyScopeEnum::SourcesWrite->value]);

    sourceMcp($plain, 'initialize', [
        'protocolVersion' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
        'capabilities' => [],
        'clientInfo' => ['name' => 'test', 'version' => '0'],
    ])->assertOk()->assertJsonPath('result.instructions', fn (string $instructions): bool => ! str_contains($instructions, 'instituta_sources'));

    $discovery = sourceMcp($plain, 'tools/list');
    $schemas = McpOutputSchemaAssertions::fromDiscovery($discovery);
    expect(array_column($discovery->json('result.tools'), 'description', 'name')['instituta_source_update'])->toContain('Whenever pending_confirmation is non-empty, send the person links.review if present, otherwise links.source');
    expect($schemas->tools())->toEqualCanonicalizing([
        'instituta_context', 'instituta_check', 'instituta_export', 'instituta_search', 'instituta_read', 'instituta_identity', 'instituta_changes', 'instituta_propose',
        'instituta_feedback', 'instituta_sources', 'instituta_source_update', 'instituta_source_sync', 'instituta_stats',
    ]);
    $outputSchemas = array_column($discovery->json('result.tools'), 'outputSchema', 'name');
    foreach ([
        'instituta_sources' => ['sources.items', 'sources.items.properties.last_sync', 'sources.items.properties.pending_requests.items', 'connections.items', 'links'],
        'instituta_source_update' => ['source', 'source.properties.last_sync', 'source.properties.pending_requests.items', 'links'],
    ] as $tool => $objectPaths) {
        foreach ($objectPaths as $path) {
            expect(data_get($outputSchemas[$tool], 'properties.'.$path.'.additionalProperties'))->toBeFalse($tool.'.'.$path);
        }
    }
    $listed = sourceTool($plain, 'instituta_sources');
    $schemas->assertOutput('instituta_sources', $listed);
    $sourceId = $listed->json('result.structuredContent.sources.0.id');
    $updated = sourceTool($plain, 'instituta_source_update', ['source_id' => $sourceId, 'sync_interval_minutes' => 0]);
    $schemas->assertOutput('instituta_source_update', $updated);
    foreach (['requested', 'coalesced'] as $sync) {
        $synced = sourceTool($plain, 'instituta_source_sync', ['source_id' => $sourceId])
            ->assertJsonPath('result.structuredContent.sync', $sync);
        $schemas->assertOutput('instituta_source_sync', $synced);
    }

    $status = sourceTool($plain, 'instituta_sources', ['source_id' => $sourceId]);
    $schemas->assertOutput('instituta_sources', $status);
    expect($listed->json('result.structuredContent.links.add_source'))->toContain('new=1')
        ->and($updated->json('result.structuredContent.source'))->toMatchArray(['sync_interval_minutes' => null, 'default_visibility' => 'internal'])
        ->and($status->json('result.structuredContent.sources.0.sync_status'))->toBe('queued');
    Queue::assertPushed(SyncSourceJob::class);
});

it('keeps a Git sync out of the MCP request on the synchronous queue', function (): void {
    Queue::shouldReceive('connection')->andReturn(new SyncQueue);
    Bus::fake([SyncSourceJob::class]);
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);

    $response = sourceTool($plain, 'instituta_source_sync', ['source_id' => $this->source->id]);

    expect(sourceToolError($response))->toBe('[request_failed] MCP source sync requires a background queue.')
        ->and($this->source->refresh()->sync_status)->toBe(SyncStatusEnum::Idle);
    Bus::assertNotDispatched(SyncSourceJob::class);
});

it('issues source scopes from the key form and describes them in the summary', function (): void {
    $this->withoutVite();
    $this->actingAs($this->owner);
    $selection = ['scope_type' => 'organisation', 'scope_id' => $this->source->organisation_id, 'principal' => 'agent', 'role' => 'owner', 'max_visibility' => 'internal', 'scopes' => ['brain:read', 'sources:write']];

    $this->getJson(route('api-keys.effective-access', $selection))->assertOk()
        ->assertJsonPath('can', fn (string $summary): bool => str_contains($summary, 'start syncs'))
        ->assertJsonPath('cannot', fn (string $summary): bool => str_contains($summary, 'never handles connection secrets'));
    $this->getJson(route('api-keys.effective-access', [...$selection, 'role' => 'member']))->assertOk()
        ->assertJsonPath('can', fn (string $summary): bool => ! str_contains($summary, 'start syncs'));

    $this->post(route('api-keys.store'), [
        'scope_type' => 'organisation', 'scope_id' => $this->source->organisation_id,
        'name' => 'Source agent', 'principal' => 'agent', 'agent_name' => 'Bot', 'role' => 'member', 'max_visibility' => 'internal',
        'sources_access' => 'write', 'expires_at' => now()->addDay()->toIso8601String(),
    ])->assertSessionHasErrors(['scopes' => 'Only owner keys can hold sources:write.']);
    $this->post(route('api-keys.store'), [
        'scope_type' => 'organisation', 'scope_id' => $this->source->organisation_id,
        'name' => 'Source agent', 'principal' => 'me', 'role' => 'owner', 'max_visibility' => 'internal',
        'sources_access' => 'write', 'expires_at' => now()->addDay()->toIso8601String(),
    ])->assertSessionHasNoErrors();

    expect(ApiKey::query()->sole()->scopes)->toBe(['brain:read', 'sources:write']);
});

/** @return array<string, mixed> */
function trustDecision(Source $source, string $level, ?string $requestId): array
{
    return [
        'trust_level' => $level, 'trust_configuration' => $source->refresh()->trustConfigurationFingerprint(),
        'confirmed' => true, 'password' => 'password', 'source_name_confirmation' => $source->name,
        ...($requestId === null ? [] : ['policy_request_id' => $requestId]),
    ];
}

it('binds the identity confirmation to the pending request the person reviewed', function (): void {
    // The proof covers the stored row, timestamps included: the restoring update must not cross a second.
    $this->freezeSecond();
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    $requestId = sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, 'trust_level' => 'reference'])
        ->json('result.structuredContent.source.pending_requests.0.id');
    $url = route('repositories.trust.update', $this->source);
    $decision = trustDecision($this->source, 'reference', $requestId);
    $this->withoutAutomaticIdentityConfirmation()->actingAs($this->owner);

    $context = $this->patchJson($url, $decision)->assertStatus(423)->json('context');
    $proof = [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($context)['proof']];

    // The same request ID with different stored content is another request.
    SourcePolicyRequest::query()->whereKey($requestId)->update(['trust_level' => 'authoritative']);
    $this->patchJson($url, $decision, $proof)->assertStatus(423);
    expect($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted);

    SourcePolicyRequest::query()->whereKey($requestId)->update(['trust_level' => 'reference']);
    $this->patch($url, $decision, $proof)->assertSessionHasNoErrors();
    expect($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Reference)
        ->and(SourcePolicyRequest::query()->exists())->toBeFalse();
});

it('needs more than a password to apply an agent’s request for Rules to follow, whatever the form submits', function (string $submitted): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    $requestId = sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, 'trust_level' => 'authoritative'])
        ->json('result.structuredContent.source.pending_requests.0.id');
    $this->withoutAutomaticIdentityConfirmation()->actingAs($this->owner);

    // The level the agent asked for is read from the stored request, not from the form.
    $context = $this->patchJson(route('repositories.trust.update', $this->source), trustDecision($this->source, $submitted, $requestId))
        ->assertStatus(423)->json('context');
    $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])->assertForbidden();

    expect($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted)
        ->and(SourcePolicyRequest::query()->whereKey($requestId)->exists())->toBeTrue();
})->with(['authoritative', 'reference']);

it('refuses a replaced, replayed, mismatched or unauthorised request id and keeps every state', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    $request = fn (string $level): string => sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, 'trust_level' => $level])
        ->json('result.structuredContent.source.pending_requests.0.id');
    $decide = fn (string $level, ?string $requestId) => $this->actingAs($this->owner)
        ->patch(route('repositories.trust.update', $this->source), trustDecision($this->source, $level, $requestId));

    $replaced = $request('reference');
    $replacement = $request('authoritative');
    $decide('reference', $replaced)->assertSessionHasErrors('policy_request_id');
    expect($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted)
        ->and(SourcePolicyRequest::query()->sole()->id)->toBe($replacement);

    $decide('reference', $replacement)->assertSessionHasErrors('policy_request_id');
    expect($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted)
        ->and(SourcePolicyRequest::query()->sole()->id)->toBe($replacement);

    $decide('authoritative', $replacement)->assertSessionHasNoErrors();
    $decide('authoritative', $replacement)->assertSessionHasErrors('policy_request_id');
    expect($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Authoritative)
        ->and(Activity::query()->where('event', 'source.trust_changed')->count())->toBe(1);

    $this->source->forceFill(['maximum_trust_level' => TrustLevelEnum::Untrusted, 'trust_level' => TrustLevelEnum::Untrusted])->save();
    $unauthorised = $request('reference');
    // The key no longer holds sources:write, so it could not ask for this now.
    ApiKey::query()->update(['scopes' => [ApiKeyScopeEnum::BrainRead->value]]);
    expect(SourcePolicyRequest::query()->with('apiKey')->sole()->isEligibleFor($this->source->refresh()))->toBeFalse();
    $decide('reference', $unauthorised)->assertSessionHasErrors('policy_request_id');
    expect($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted);

    $decide('reference', null)->assertSessionHasNoErrors();
    expect($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Reference)
        ->and(SourcePolicyRequest::query()->count())->toBe(0);
});

it('refuses a request whose creator lost the owner role', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, 'allows_personal_data' => true]);

    app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Member);

    expect(SourcePolicyRequest::query()->with('apiKey')->sole()->isEligibleFor($this->source->refresh()))->toBeFalse();
});

it('names the key creator and the targeted source in the call audit, even on refusal', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);

    sourceTool($plain, 'instituta_sources');
    sourceTool($plain, 'instituta_sources', ['source_id' => $this->source->id]);
    app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Member);
    sourceTool($plain, 'instituta_source_sync', ['source_id' => $this->source->id]);

    $calls = Activity::query()->where('event', 'source.mcp_call')->orderBy('id')->get();
    expect($calls->pluck('properties.source_id')->all())->toBe([null, $this->source->id, null])
        ->and($calls[2]->properties['outcome'])->toBe('forbidden')
        ->and((int) $calls[2]->causer_id)->toBe($this->owner->id)
        ->and((int) $calls[2]->properties['creator_id'])->toBe($this->owner->id);
});

it('takes the sync decision from the queue lock, not from a stale status flag', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    $this->source->forceFill(['sync_status' => SyncStatusEnum::Queued])->save();

    expect(sourceTool($plain, 'instituta_source_sync', ['source_id' => $this->source->id])->json('result.structuredContent.sync'))->toBe('requested')
        ->and(sourceTool($plain, 'instituta_source_sync', ['source_id' => $this->source->id])->json('result.structuredContent.sync'))->toBe('coalesced');
    Queue::assertPushed(SyncSourceJob::class, 1);
});

it('refuses a source write while another call holds the reservation lock', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    $lock = Cache::lock('mcp-source-write:'.ApiKey::query()->value('id').':reservation', 10);
    $lock->get();

    expect(sourceToolError(sourceTool($plain, 'instituta_source_sync', ['source_id' => $this->source->id])))->toStartWith('[rate_limited]');
    Queue::assertNothingPushed();
    $lock->release();
});

it('refuses a request once its source moves beyond the requesting key', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    $requestId = sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, 'trust_level' => 'reference'])
        ->json('result.structuredContent.source.pending_requests.0.id');

    // Above the key's Internal ceiling; the trust fingerprint does not cover visibility.
    $this->source->forceFill(['default_visibility' => VisibilityEnum::Restricted])->save();

    expect(SourcePolicyRequest::query()->with('apiKey.principal')->sole()->isEligibleFor($this->source->refresh()))->toBeFalse();
    $this->actingAs($this->owner)->patch(route('repositories.trust.update', $this->source), trustDecision($this->source, 'reference', $requestId))
        ->assertSessionHasErrors('policy_request_id');
    expect($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted)
        ->and(SourcePolicyRequest::query()->count())->toBe(1);
});

it('lists pending requests from several keys', function (): void {
    $other = Source::factory()->github()->shared()->create(['organisation_id' => $this->organisation->id]);
    $first = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    $second = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    $schemas = McpOutputSchemaAssertions::fromDiscovery(sourceMcp($first, 'tools/list'));
    $trustUpdate = sourceTool($first, 'instituta_source_update', ['source_id' => $this->source->id, 'trust_level' => 'reference']);
    $personalDataUpdate = sourceTool($second, 'instituta_source_update', ['source_id' => $other->id, 'allows_personal_data' => true]);
    $schemas->assertOutput('instituta_source_update', $trustUpdate);
    $schemas->assertOutput('instituta_source_update', $personalDataUpdate);

    $response = sourceTool($first, 'instituta_sources');
    $schemas->assertOutput('instituta_sources', $response);
    $sources = $response->json('result.structuredContent.sources');

    expect(collect($sources)->sum(fn (array $source): int => count($source['pending_requests'])))->toBe(2);
});

it('locks the key\'s owner chain, the key and the organisation before the source, as client offboarding does', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, 'trust_level' => 'reference']);

    $first = fn (string $pattern): int|false => collect($sql)->search(fn (string $query): bool => preg_match($pattern, $query) === 1);
    $principals = $first('/^select "principals"\.\* from "principals" where "id" in \(.*\) order by "id" asc/');
    $key = $first('/^select "api_keys"\.\* from "api_keys" where "id" in \(.*\) order by "id" asc/');
    $organisation = $first('/^select \* from "organisations" where "organisations"\."id" = \? limit 1/');
    $source = $first('/from "sources" .*"sources"\."id" = \?/');

    expect([$principals, $key, $organisation, $source])->not->toContain(false)
        ->and($principals)->toBeLessThan($key)
        ->and($key)->toBeLessThan($organisation)
        ->and($organisation)->toBeLessThan($source);
});

it('refuses a source write whose key was revoked after authentication, judging the locked key row', function (): void {
    sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    $key = ApiKey::query()->latest('created_at')->firstOrFail();
    $sources = app(McpSourceManagementService::class);
    $actor = $sources->actor($key, app(BrainRequestScopeService::class)->fromApiKey($key), ApiKeyScopeEnum::SourcesWrite);
    ApiKey::query()->whereKey($key->id)->update(['revoked_at' => now()]);

    expect(fn () => DB::transaction(fn () => $sources->manageableSource($actor, $this->source->id)))
        ->toThrow(fn (ContractException $exception) => expect($exception->errorCode)->toBe(ContractErrorCodeEnum::Unauthenticated));
});

it('refuses a source whose perimeter columns changed between the perimeter read and its lock', function (string $column, mixed $value): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    $sourceId = $this->source->id;
    $hasMoved = false;
    // Right after the perimeter read and before the locking read: a writer that committed meanwhile.
    DB::listen(function (QueryExecuted $query) use ($sourceId, $column, $value, &$hasMoved): void {
        if (! $hasMoved && str_contains($query->sql, 'as "sources"') && in_array($sourceId, $query->bindings, true)) {
            $hasMoved = true;
            DB::table('sources')->where('id', $sourceId)->update([$column => $value]);
        }
    });

    expect(sourceToolError(sourceTool($plain, 'instituta_source_update', ['source_id' => $sourceId, 'sync_interval_minutes' => 30])))->toContain('No source with this source_id')
        ->and($hasMoved)->toBeTrue()
        ->and(Source::query()->findOrFail($sourceId)->sync_interval_minutes)->not->toBe(30);
})->with([
    'folder' => ['path', 'elsewhere'],
    'visibility' => ['default_visibility', 'restricted'],
]);

it('never locks a source of another organisation', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    $foreign = Source::factory()->github()->shared()->create();
    $foreignReads = [];
    DB::listen(function (QueryExecuted $query) use ($foreign, &$foreignReads): void {
        if (str_starts_with($query->sql, 'select * from "sources" where') && in_array($foreign->id, $query->bindings, true)) {
            $foreignReads[] = $query->sql;
        }
    });

    expect(sourceToolError(sourceTool($plain, 'instituta_source_update', ['source_id' => $foreign->id, 'sync_interval_minutes' => 30])))->toContain('No source with this source_id')
        ->and($foreignReads)->toBe([]);
});

it('returns the next source page without mixing it with connection paging', function (): void {
    $sources = Source::factory()->github()->shared()->count(27)->create(['organisation_id' => $this->organisation->id]);
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesRead->value]);
    $first = sourceTool($plain, 'instituta_sources')->json('result.structuredContent');
    $second = sourceTool($plain, 'instituta_sources', ['cursor' => $first['next_cursor']])->json('result.structuredContent');

    expect($first['sources'])->toHaveCount(McpSourceManagementService::LIST_LIMIT)
        ->and($second['next_cursor'])->toBeNull()
        ->and($second['connections'])->toBe($first['connections'])
        ->and(array_column([...$first['sources'], ...$second['sources']], 'id'))->toEqualCanonicalizing([
            $this->source->id, ...$sources->modelKeys(),
        ]);
});
