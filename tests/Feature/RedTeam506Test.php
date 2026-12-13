<?php

declare(strict_types=1);

/**
 * Red-team probes for PR #506 (issuer organisation binding and per-key rate limits).
 */

use App\Actions\CreateApiKeyAction;
use App\Actions\CreateBrainApiKeyAction;
use App\Actions\RotateApiKeyAction;
use App\Actions\WriteBrainGrantAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\BrainGrantData;
use App\Data\CreateBrainApiKeyData;
use App\Enums\ApiKeyScopeEnum;
use App\Exceptions\ApiKeyScopeException;
use App\Jobs\MaterialiseProposalJob;
use App\Mcp\Servers\HttpBrainServer;
use App\Mcp\Tools\Http\InstitutaProposeTool;
use App\Models\Activity;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Rules\IpAllowlistEntryRule;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\Authorization\BrainGrantService;
use App\Services\BrainRequestScopeService;
use App\Services\BrainWriteGateService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use Illuminate\Testing\TestResponse;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use Qiick\ApiKeys\FailedAttemptLimiter;

function probeOrgWithPrincipal(RoleEnum $role, ?User $user = null): array
{
    $org = Organisation::factory()->create();
    Source::factory()->for($org)->create();
    $principal = Principal::factory()->create(['organisation_id' => $org->id] + ($user ? ['user_id' => $user->id] : []));
    $grant = createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => $role,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    return [$org, $principal, $grant];
}

function probeIssue(Principal $principal, string $orgId, RoleEnum $role, array $scopes, ?User $createdBy = null, array $extra = []): array
{
    return app(CreateApiKeyAction::class)->execute(...[
        'principal' => $principal,
        'name' => 'probe',
        'scopeType' => ScopeTypeEnum::Organisation,
        'scopeId' => $orgId,
        'role' => $role,
        'maxVisibility' => VisibilityEnum::Restricted,
        'scopes' => $scopes,
        'expiresAt' => now()->addDay(),
        'createdBy' => $createdBy,
        ...$extra,
    ]);
}

function probeUiKey(Principal $owner, string $orgId, User $user, string $agentName, array $pathPrefixes): array
{
    $perimeter = app(BrainRequestScopeService::class)->forScope($owner, ScopeTypeEnum::Organisation, $orgId);

    return app(CreateBrainApiKeyAction::class)->execute($owner, $perimeter, new CreateBrainApiKeyData(
        name: 'ui', agentName: $agentName, role: RoleEnum::Member, maxVisibility: VisibilityEnum::Internal,
        canWrite: true, expiresAt: CarbonImmutable::now()->addDay(), pathPrefixes: $pathPrefixes,
    ), $user);
}

function probeProposal(string $plain, string $path = 'rules/probe.md'): TestResponse
{
    return test()->postJson('/api/v1/proposals', [
        'action' => 'create',
        'stable_key' => 'rules/probe-'.md5($path),
        'title' => 'Probe',
        'path' => $path,
        'body' => '# probe',
    ], ['Authorization' => 'Bearer '.$plain]);
}

$rw = [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value];

it('P1 no global switch: a member write key opens a proposal with config untouched', function () use ($rw): void {
    [$org, $principal] = probeOrgWithPrincipal(RoleEnum::Member);
    $key = probeIssue($principal, $org->id, RoleEnum::Member, $rw);

    probeProposal($key['plain'])->assertCreated()->assertJsonPath('status', 'open');
});

it('P2 guest principal cannot get brain:write even with a member key role (OAuth path shape)', function () use ($rw): void {
    [$org, $principal] = probeOrgWithPrincipal(RoleEnum::Guest);

    expect(fn () => probeIssue($principal, $org->id, RoleEnum::Member, $rw))->toThrow(ApiKeyScopeException::class);
});

it('P3 a member principal cannot mint an owner-role key (role ceiling)', function () use ($rw): void {
    [$org, $principal] = probeOrgWithPrincipal(RoleEnum::Member);

    expect(fn () => probeIssue($principal, $org->id, RoleEnum::Owner, $rw))->toThrow(InvalidArgumentException::class);
});

it('P4 issuer who is only a guest cannot issue brain:write for a member principal', function () use ($rw): void {
    $guestUser = User::factory()->create();
    [$org, $principal] = probeOrgWithPrincipal(RoleEnum::Member);
    $issuerPrincipal = Principal::factory()->create(['organisation_id' => $org->id, 'user_id' => $guestUser->id]);
    createBrainGrant(['principal_id' => $issuerPrincipal->id, 'scope_id' => $org->id, 'role' => RoleEnum::Guest]);

    expect(fn () => probeIssue($principal, $org->id, RoleEnum::Member, $rw, $guestUser))->toThrow(ApiKeyScopeException::class);
});

it('P5 issuer check uses the human principal in the key organisation', function () use ($rw): void {
    $user = User::factory()->create();
    [$orgA] = probeOrgWithPrincipal(RoleEnum::Guest, $user);
    [$orgB, $ownerB] = probeOrgWithPrincipal(RoleEnum::Owner, $user);

    // Guest elsewhere must not block Write issuance here.
    $issued = probeIssue($ownerB, $orgB->id, RoleEnum::Owner, $rw, $user);
    expect($issued['key']->hasScope(ApiKeyScopeEnum::BrainWrite))->toBeTrue();

    // Guest in this organisation still refuses Write for a member principal here.
    $memberInA = Principal::factory()->create(['organisation_id' => $orgA->id]);
    createBrainGrant([
        'principal_id' => $memberInA->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $orgA->id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    expect(fn () => probeIssue($memberInA, $orgA->id, RoleEnum::Member, $rw, $user))
        ->toThrow(ApiKeyScopeException::class, 'Only users who can propose Brain changes may issue brain:write keys.');
});

it('P6 demoting the principal to guest after issuance stops the write key from proposing', function () use ($rw): void {
    [$org, $principal, $grant] = probeOrgWithPrincipal(RoleEnum::Member);
    $key = probeIssue($principal, $org->id, RoleEnum::Member, $rw);

    app(BrainGrantGovernanceService::class)->provision(fn () => app(WriteBrainGrantAction::class)->execute(
        GrantSubjectEnum::Principal, $principal->id, $org->id,
        new BrainGrantData($org->id, ScopeTypeEnum::Organisation, RoleEnum::Guest, VisibilityEnum::Restricted, [], [], null, $grant->publicId),
        isProvisioning: true,
    ));

    expect(probeProposal($key['plain'])->status())->not->toBe(201);
});

it('P7 rotation keeps brain:write but rotating after demotion still cannot propose', function () use ($rw): void {
    [$org, $principal, $grant] = probeOrgWithPrincipal(RoleEnum::Member);
    $key = probeIssue($principal, $org->id, RoleEnum::Member, $rw);
    app(BrainGrantGovernanceService::class)->provision(fn () => app(WriteBrainGrantAction::class)->execute(
        GrantSubjectEnum::Principal, $principal->id, $org->id,
        new BrainGrantData($org->id, ScopeTypeEnum::Organisation, RoleEnum::Guest, VisibilityEnum::Restricted, [], [], null, $grant->publicId),
        isProvisioning: true,
    ));
    $rotated = app(RotateApiKeyAction::class)->execute($key['key']->fresh());

    expect($rotated['key']->scopes)->toContain('brain:write');
    expect(probeProposal($rotated['plain'])->status())->not->toBe(201);
});

it('P8 MCP cannot decide proposals; REST is the only key decision surface', function (): void {
    $gate = app(BrainWriteGateService::class);
    expect(method_exists($gate, 'isMcpWriteEnabled'))->toBeFalse()
        ->and(method_exists($gate, 'isApiWriteEnabled'))->toBeFalse()
        ->and(config('instituta.mcp.write_enabled'))->toBeNull()
        ->and(config('instituta.api.write_enabled'))->toBeNull();
});

it('P9 a person write key accepts a proposal its own agent opened (two keys of one human = durable change, no UI)', function () use ($rw): void {
    Queue::fake();
    $user = User::factory()->create();
    [$org, $person] = probeOrgWithPrincipal(RoleEnum::Owner, $user);
    $agentKey = probeUiKey($person, $org->id, $user, 'bot', []);
    $personKey = probeIssue($person, $org->id, RoleEnum::Owner, $rw, $user);

    $id = probeProposal($agentKey['plain'])->assertCreated()->json('id');

    $this->patchJson('/api/v1/proposals/'.$id, ['status' => 'accepted'], ['Authorization' => 'Bearer '.$personKey['plain']])
        ->assertOk()->assertJsonPath('status', 'accepted');
    Queue::assertPushed(MaterialiseProposalJob::class);
});

it('P10 per-key rate limit returns 429 and is per key', function (): void {
    [$org, $principal] = probeOrgWithPrincipal(RoleEnum::Member);
    $a = probeIssue($principal, $org->id, RoleEnum::Member, ['brain:read'], null, ['rateLimitPerMinute' => 2]);
    $b = probeIssue($principal, $org->id, RoleEnum::Member, ['brain:read'], null, ['rateLimitPerMinute' => 2]);

    foreach ([200, 200, 429] as $expected) {
        $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$a['plain']])->assertStatus($expected);
    }
    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$b['plain']])->assertOk();
    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$a['plain']])->assertJsonPath('error', 'rate_limited');
});

it('P11 a per-key limit above INSTITUTA_MCP_RATE_LIMIT is not capped by the route throttle', function (): void {
    config(['instituta.mcp.rate_limit_per_minute' => 3]);
    [$org, $principal] = probeOrgWithPrincipal(RoleEnum::Member);
    $key = probeIssue($principal, $org->id, RoleEnum::Member, ['brain:read'], null, ['rateLimitPerMinute' => 100]);

    for ($attempt = 0; $attempt < 4; $attempt++) {
        $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$key['plain']])->assertOk();
    }
});

it('P12 IP allowlist ignores X-Forwarded-For without a trusted proxy', function (): void {
    [$org, $principal] = probeOrgWithPrincipal(RoleEnum::Member);
    $key = probeIssue($principal, $org->id, RoleEnum::Member, ['brain:read'], null, ['ipAllowlist' => ['203.0.113.10']]);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
        ->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$key['plain'], 'X-Forwarded-For' => '203.0.113.10'])
        ->assertForbidden();
});

it('P13 on Laravel Cloud a spoofed leftmost X-Forwarded-For entry does not pass the allowlist', function (): void {
    $_SERVER['LARAVEL_CLOUD'] = '1';
    try {
        [$org, $principal] = probeOrgWithPrincipal(RoleEnum::Member);
        $key = probeIssue($principal, $org->id, RoleEnum::Member, ['brain:read'], null, ['ipAllowlist' => ['203.0.113.10']]);
        $headers = ['Authorization' => 'Bearer '.$key['plain']];

        // Attacker 198.51.100.7 sends XFF: 203.0.113.10; the Cloud edge appends the real client.
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])
            ->getJson('/api/v1/scopes', $headers + ['X-Forwarded-For' => '203.0.113.10, 198.51.100.7'])
            ->assertForbidden();

        // Real allowed client behind the edge.
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])
            ->getJson('/api/v1/scopes', $headers + ['X-Forwarded-For' => '203.0.113.10'])
            ->assertOk();
    } finally {
        unset($_SERVER['LARAVEL_CLOUD']);
    }
});

it('P14 an IPv4-mapped client address matches its allowlisted IPv4 form (no validator/matcher drift)', function (): void {
    [$org, $principal] = probeOrgWithPrincipal(RoleEnum::Member);
    $key = probeIssue($principal, $org->id, RoleEnum::Member, ['brain:read'], null, ['ipAllowlist' => ['203.0.113.10']]);

    $this->withServerVariables(['REMOTE_ADDR' => '::ffff:203.0.113.10'])
        ->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$key['plain']])
        ->assertOk();
});

it('P15 the allowlist rule refuses match-all and malformed entries', function (string $entry, bool $ok): void {
    $passes = Validator::make(['e' => $entry], ['e' => [new IpAllowlistEntryRule]])->passes();
    expect($passes)->toBe($ok);
})->with([
    ['0.0.0.0/0', false], ['::/0', false], ['1.2.3.4/00', false], ['::ffff:1.2.3.4/96', false],
    ['10.0.0.0/33', false], ['fe80::1%eth0', false], ['not-an-ip', false], ['203.0.113.0/24', true], ['2001:db8::/32', true],
]);

it('P16 create form rejects rate limit 0 and a non-array allowlist', function (): void {
    // Same rules as StoreApiKeyRequest::rules() at 67c8a40 (rules() needs a session perimeter).
    $v = Validator::make(['rate_limit_per_minute' => 0, 'ip_allowlist' => '0.0.0.0/0'], [
        'rate_limit_per_minute' => ['nullable', 'integer', 'min:1', 'max:10000'], 'ip_allowlist' => ['nullable', 'array'],
    ]);
    expect($v->errors()->keys())->toContain('rate_limit_per_minute', 'ip_allowlist');
});

it('P17 neither the plain secret nor its hash reaches the activity log', function () use ($rw): void {
    [$org, $principal] = probeOrgWithPrincipal(RoleEnum::Member);
    $key = probeIssue($principal, $org->id, RoleEnum::Member, $rw, null, ['ipAllowlist' => ['203.0.113.10'], 'rateLimitPerMinute' => 5]);
    app(RotateApiKeyAction::class)->execute($key['key']->fresh());

    $log = Activity::query()->get()->map(fn ($a) => json_encode($a->getAttributes()))->implode("\n");
    expect($log)->not->toContain($key['plain'])->not->toContain($key['key']->key_hash);
});

it('P18 a key from organisation A cannot see or decide organisation B proposals, nor claim its org header', function () use ($rw): void {
    [$orgA, $pa] = probeOrgWithPrincipal(RoleEnum::Owner);
    [$orgB, $pb] = probeOrgWithPrincipal(RoleEnum::Owner);
    $ka = probeIssue($pa, $orgA->id, RoleEnum::Owner, $rw);
    $kb = probeIssue($pb, $orgB->id, RoleEnum::Owner, $rw);
    $id = probeProposal($kb['plain'])->assertCreated()->json('id');

    $this->patchJson('/api/v1/proposals/'.$id, ['status' => 'rejected'], ['Authorization' => 'Bearer '.$ka['plain']])->assertNotFound();
    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$ka['plain'], 'X-Instituta-Organisation' => $orgB->id])->assertUnauthorized();
    expect(Proposal::query()->find($id)->status->value)->toBe('open');
});

it('P19 an agent key limited to a folder cannot propose outside it', function (): void {
    $user = User::factory()->create();
    [$org, $person] = probeOrgWithPrincipal(RoleEnum::Owner, $user);
    $key = probeUiKey($person, $org->id, $user, 'bot', ['rules']);

    probeProposal($key['plain'], 'rules/in.md')->assertCreated();
    expect(probeProposal($key['plain'], 'secrets/out.md')->status())->not->toBe(201);
});

it('P20 a guest perimeter cannot propose even with a stored brain:write key row', function () use ($rw): void {
    [$org, $principal] = probeOrgWithPrincipal(RoleEnum::Member);
    $key = probeIssue($principal, $org->id, RoleEnum::Member, ['brain:read']);
    // Force a write scope onto a key whose ceiling role is guest: refusal must still hold at use time.
    $key['key']->forceFill(['scopes' => $rw, 'role' => RoleEnum::Guest])->save();
    $ceiling = Principal::query()->findOrFail($key['key']->ceiling_principal_id);
    $grant = app(BrainGrantService::class)->directScopeGrant($ceiling, ScopeTypeEnum::Organisation, $org->id);
    app(BrainGrantGovernanceService::class)->provision(fn () => app(WriteBrainGrantAction::class)->execute(
        GrantSubjectEnum::Principal, $ceiling->id, $org->id,
        new BrainGrantData($org->id, ScopeTypeEnum::Organisation, RoleEnum::Guest, VisibilityEnum::Restricted, [], [], null, $grant->publicId),
        isProvisioning: true,
    ));

    probeProposal($key['plain'])->assertForbidden()->assertJsonPath('error', 'guest_refused');
});

it('P21 a person demoted to guest can no longer decide proposals with a Write key issued while they were a member', function () use ($rw): void {
    Queue::fake();
    [$org, $principal, $grant] = probeOrgWithPrincipal(RoleEnum::Member);
    $key = probeIssue($principal, $org->id, RoleEnum::Member, $rw);
    $other = Principal::factory()->create(['organisation_id' => $org->id]);
    createBrainGrant(['principal_id' => $other->id, 'scope_id' => $org->id, 'role' => RoleEnum::Member, 'max_visibility' => VisibilityEnum::Restricted]);
    $otherKey = probeIssue($other, $org->id, RoleEnum::Member, $rw);
    $id = probeProposal($otherKey['plain'])->assertCreated()->json('id');

    app(BrainGrantGovernanceService::class)->provision(fn () => app(WriteBrainGrantAction::class)->execute(
        GrantSubjectEnum::Principal, $principal->id, $org->id,
        new BrainGrantData($org->id, ScopeTypeEnum::Organisation, RoleEnum::Guest, VisibilityEnum::Restricted, [], [], null, $grant->publicId),
        isProvisioning: true,
    ));

    $response = $this->patchJson('/api/v1/proposals/'.$id, ['status' => 'accepted'], ['Authorization' => 'Bearer '.$key['plain']]);
    // The gate still sees the ceiling role (member); the access engine refuses with out_of_perimeter.
    $response->assertStatus(422)->assertJsonPath('error', 'out_of_perimeter');
    expect(Proposal::query()->find($id)->status->value)->toBe('open');
    Queue::assertNotPushed(MaterialiseProposalJob::class);
});

it('P22 MCP instituta_propose opens a proposal with a member Write key and refuses a Read key, with no switch', function () use ($rw): void {
    [$org, $principal] = probeOrgWithPrincipal(RoleEnum::Member);
    $payload = ['action' => 'create', 'stable_key' => 'rules/mcp-probe', 'title' => 'Probe', 'path' => 'rules/mcp-probe.md', 'body' => '# probe'];

    foreach ([[['brain:read'], false], [$rw, true]] as [$scopes, $allowed]) {
        $key = probeIssue($principal, $org->id, RoleEnum::Member, $scopes)['key']->fresh('principal');
        request()->attributes->set('instituta.api_key', $key);
        request()->attributes->set('instituta.perimeter', app(BrainRequestScopeService::class)->fromApiKey($key));
        $response = HttpBrainServer::tool(InstitutaProposeTool::class, $payload);
        $allowed ? $response->assertHasNoErrors() : $response->assertHasErrors();
    }

    expect(Proposal::query()->where('stable_key', 'rules/mcp-probe')->value('status')->value)->toBe('open');
});

/**
 * Rebind the package failed-attempt limiter (singleton is sized at first resolve).
 */
function probeBindFailedAttemptLimit(int $maxPerMinute): void
{
    app()->forgetInstance(FailedAttemptLimiter::class);
    app()->instance(
        FailedAttemptLimiter::class,
        new FailedAttemptLimiter(app(AttemptLimiterContract::class), $maxPerMinute),
    );
}

it('P23 invalid keys are rate-limited per IP on REST and MCP after the failed-attempt ceiling', function (): void {
    config(['instituta.mcp.enabled' => true]);
    probeBindFailedAttemptLimit(3);

    $restStatuses = [];
    $mcpStatuses = [];

    for ($attempt = 0; $attempt < 5; $attempt++) {
        $restStatuses[] = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
            ->getJson('/api/v1/scopes', ['Authorization' => 'Bearer ins_test_AAAAAAAA_'.str_repeat('b', 32)])
            ->status();
        $mcpStatuses[] = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.51'])
            ->postJson('/mcp', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/list',
            ], [
                'Authorization' => 'Bearer ins_test_BBBBBBBB_'.str_repeat('c', 32),
                'Accept' => 'application/json, text/event-stream',
            ])
            ->status();
    }

    expect($restStatuses)->toBe([401, 401, 401, 429, 429])
        ->and($mcpStatuses)->toBe([401, 401, 401, 429, 429]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
        ->getJson('/api/v1/scopes', ['Authorization' => 'Bearer ins_test_AAAAAAAA_'.str_repeat('b', 32)])
        ->assertStatus(429)
        ->assertJsonPath('error', 'rate_limited')
        ->assertHeader('Retry-After');
});

it('P23b missing Authorization on REST is rate-limited per IP', function (): void {
    probeBindFailedAttemptLimit(2);

    $statuses = [];

    for ($attempt = 0; $attempt < 4; $attempt++) {
        $statuses[] = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.52'])
            ->getJson('/api/v1/scopes')
            ->status();
    }

    expect($statuses)->toBe([401, 401, 429, 429]);
});

it('P24 a valid key with no per-key limit falls back to API_DEFAULT_RATE_LIMIT_PER_MINUTE', function (): void {
    config(['api.default_rate_limit_per_minute' => 2, 'instituta.mcp.rate_limit_per_minute' => 1000]);
    [$org, $principal] = probeOrgWithPrincipal(RoleEnum::Member);
    $key = probeIssue($principal, $org->id, RoleEnum::Member, ['brain:read']);

    expect([
        $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$key['plain']])->status(),
        $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$key['plain']])->status(),
        $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$key['plain']])->status(),
    ])->toBe([200, 200, 429]);
});
