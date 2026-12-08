<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\RoleEnum as ApplicationRoleEnum;
use App\Exceptions\ApiKeyScopeException;
use App\Jobs\SyncSourceJob;
use App\Models\ApiKey;
use App\Models\GitCredential;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\SourcePolicyRequest;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Mcp\Enums\ProtocolVersion;
use Spatie\Activitylog\Models\Activity;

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
function sourceKey(User $creator, array $scopes, RoleEnum $role = RoleEnum::Owner): string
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
        ->and($names($reader))->toContain('instituta_sources')->not->toContain('instituta_source_add');

    expect(sourceToolError(sourceTool($brainOnly, 'instituta_sources')))->toStartWith('[ability_missing]')
        ->and(sourceToolError(sourceTool($reader, 'instituta_source_sync', ['source_id' => $this->source->id])))->toStartWith('[ability_missing]');
    Queue::assertNothingPushed();
});

it('lists sources and connections without secrets or hints', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesRead->value]);

    $result = sourceTool($plain, 'instituta_sources')->json('result.structuredContent');

    expect($result['sources'])->toHaveCount(1)
        ->and($result['sources'][0])->toMatchArray(['id' => $this->source->id, 'name' => 'Handbook', 'trust_level' => 'untrusted'])
        ->and($result['connections'])->toBe([[
            'id' => $this->connection->id,
            'name' => 'GitHub read',
            'host' => 'github.com',
            'kind' => 'github_fine_grained',
            'is_read_only' => (bool) $this->connection->is_read_only,
            'expires_at' => $this->connection->expires_at->toIso8601String(),
        ]])
        ->and($result['links']['connections'])->toContain('tab=connections')
        ->and(json_encode($result))->not->toContain($this->connection->secret)->not->toContain('secret_hint');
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

it('refuses secrets in any argument before changing anything', function (array $arguments): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);

    $message = sourceToolError(sourceTool($plain, 'instituta_source_add', ['name' => 'Ops', 'remote_url' => 'https://github.com/acme/ops', ...$arguments]));

    expect($message)->toStartWith('[validation_failed]')->toContain('never accepts')
        ->and(Source::query()->count())->toBe(1);
})->with([
    'token argument' => [['token' => 'anything']],
    'credentials in the URL' => [['remote_url' => 'https://x-access-token:abc@github.com/acme/ops']],
    'GitHub token in a value' => [['ref' => 'ghp_'.str_repeat('a1B2', 9)]],
    'private key' => [['path' => "-----BEGIN OPENSSH PRIVATE KEY-----\nabc"]],
]);

it('adds a source with an existing connection and records trust and personal data as requests', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);

    $result = sourceTool($plain, 'instituta_source_add', [
        'name' => 'Ops',
        'remote_url' => 'https://github.com/acme/ops',
        'connection_id' => $this->connection->id,
        'trust_level' => 'authoritative',
        'allows_personal_data' => true,
    ])->json('result.structuredContent');

    $source = Source::query()->where('name', 'Ops')->firstOrFail();
    expect($result['pending_confirmation'])->toBe(['trust', 'personal_data'])
        ->and($result['links']['source'])->toContain('edit='.$source->id)
        ->and($source->git_credential_id)->toBe($this->connection->id)
        ->and($source->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted)
        ->and($source->personal_data_consent_id)->toBeNull()
        ->and(SourcePolicyRequest::query()->where('source_id', $source->id)->count())->toBe(2);
    Queue::assertPushed(SyncSourceJob::class);

    $audit = Activity::query()->where('event', 'source.added_via_mcp')->sole();
    expect((int) $audit->causer_id)->toBe($this->owner->id)
        ->and($audit->properties['api_key_id'])->toBe(ApiKey::query()->value('id'));
});

it('refuses a connection of another organisation or host and visibility above the key', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);
    $foreign = GitCredential::factory()->create();

    expect(sourceToolError(sourceTool($plain, 'instituta_source_add', ['name' => 'Ops', 'remote_url' => 'https://github.com/acme/ops', 'connection_id' => $foreign->id])))
        ->toStartWith('[validation_failed]')
        ->and(sourceToolError(sourceTool($plain, 'instituta_source_add', ['name' => 'Ops', 'remote_url' => 'https://gitlab.com/acme/ops', 'connection_id' => $this->connection->id])))
        ->toStartWith('[validation_failed]')
        ->and(sourceToolError(sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, 'default_visibility' => 'restricted'])))
        ->toStartWith('[forbidden]')
        ->and(Source::query()->count())->toBe(1);
});

it('never raises trust over MCP and lets a person confirm the request', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);

    $result = sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, 'trust_level' => 'reference'])->json('result.structuredContent');

    expect($result['pending_confirmation'])->toBe(['trust'])
        ->and($result['source']['pending_requests'][0])->toMatchArray(['kind' => 'trust', 'trust_level' => 'reference'])
        ->and($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted);
    $this->withoutVite()->actingAs($this->owner)->get(route('repositories.index', ['edit' => $this->source->id]))
        ->assertInertia(fn (Assert $page) => $page->where('sources.0.requested_trust_level', 'reference'));

    $this->actingAs($this->owner)->patch(route('repositories.trust.update', $this->source), [
        'trust_level' => 'reference',
        'trust_configuration' => $this->source->trustConfigurationFingerprint(),
        'confirmed' => true,
        'password' => 'password',
    ])->assertSessionHasNoErrors();

    expect($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Reference)
        ->and(SourcePolicyRequest::query()->count())->toBe(0);
});

it('lowers trust directly only for a creator with the trust permission', function (): void {
    $this->source->forceFill(['maximum_trust_level' => TrustLevelEnum::Reference])->save();
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);

    sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, 'trust_level' => 'untrusted']);
    expect($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted);

    $this->source->forceFill(['maximum_trust_level' => TrustLevelEnum::Reference])->save();
    $ownerWithoutTrust = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($ownerWithoutTrust, $this->organisation, RoleEnum::Owner);
    assignOrganisationRole($ownerWithoutTrust, ApplicationRoleEnum::Reader, $this->organisation->id);
    $plain = sourceKey($ownerWithoutTrust, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);

    expect(sourceToolError(sourceTool($plain, 'instituta_source_update', ['source_id' => $this->source->id, 'name' => 'Renamed', 'trust_level' => 'untrusted'])))
        ->toStartWith('[forbidden]')
        ->and($this->source->refresh()->name)->toBe('Handbook');
});

it('runs the whole source flow over MCP', function (): void {
    $plain = sourceKey($this->owner, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value]);

    sourceMcp($plain, 'initialize', [
        'protocolVersion' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
        'capabilities' => [],
        'clientInfo' => ['name' => 'test', 'version' => '0'],
    ])->assertOk()->assertJsonPath('result.instructions', fn (string $instructions): bool => str_contains($instructions, 'instituta_sources'));

    $listed = sourceTool($plain, 'instituta_sources')->json('result.structuredContent');
    $added = sourceTool($plain, 'instituta_source_add', [
        'name' => 'Ops', 'remote_url' => 'https://github.com/acme/ops', 'connection_id' => $listed['connections'][0]['id'],
    ])->json('result.structuredContent.source');
    $updated = sourceTool($plain, 'instituta_source_update', [
        'source_id' => $added['id'], 'name' => 'Operations', 'sync_interval_minutes' => 0,
    ])->json('result.structuredContent.source');
    sourceTool($plain, 'instituta_source_sync', ['source_id' => $added['id']]);
    $status = sourceTool($plain, 'instituta_sources', ['source_id' => $added['id']])->json('result.structuredContent.sources');

    expect($updated)->toMatchArray(['name' => 'Operations', 'sync_interval_minutes' => null])
        ->and($status)->toHaveCount(1)
        ->and($status[0]['sync_status'])->toBe('queued')
        ->and(Activity::query()->where('properties->channel', 'mcp')->pluck('event')->all())
        ->toBe(['source.added_via_mcp', 'source.updated_via_mcp', 'source.sync_requested']);
});

it('issues source scopes from the key form and describes them in the summary', function (): void {
    $this->withoutVite();
    $this->actingAs($this->owner);
    $selection = ['principal' => 'agent', 'role' => 'owner', 'max_visibility' => 'internal', 'scopes' => ['brain:read', 'sources:write']];

    $this->getJson(route('api-keys.effective-access', $selection))->assertOk()
        ->assertJsonPath('can', fn (string $summary): bool => str_contains($summary, 'add sources with an existing connection'))
        ->assertJsonPath('cannot', fn (string $summary): bool => str_contains($summary, 'never handles connection secrets'));
    $this->getJson(route('api-keys.effective-access', [...$selection, 'role' => 'member']))->assertOk()
        ->assertJsonPath('can', fn (string $summary): bool => ! str_contains($summary, 'add sources'));

    $this->post(route('api-keys.store'), [
        'name' => 'Source agent', 'principal' => 'agent', 'agent_name' => 'Bot', 'role' => 'member', 'max_visibility' => 'internal',
        'sources_access' => 'write', 'expires_at' => now()->addDay()->toIso8601String(),
    ])->assertSessionHasErrors(['scopes' => 'Only owner keys can hold sources:write.']);
    $this->post(route('api-keys.store'), [
        'name' => 'Source agent', 'principal' => 'me', 'role' => 'owner', 'max_visibility' => 'internal',
        'sources_access' => 'write', 'expires_at' => now()->addDay()->toIso8601String(),
    ])->assertSessionHasNoErrors();

    expect(ApiKey::query()->sole()->scopes)->toBe(['brain:read', 'sources:write']);
});
