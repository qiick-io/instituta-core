<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Jobs\MaterialiseProposalJob;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\ContractCall;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use Illuminate\Support\Facades\Queue;

/**
 * @return array{org: Organisation, principal: Principal, key: ApiKey, plain: string}
 */
function writeSeedOwnerKey(bool $withWriteAbility = true): array
{
    config([
        'instituta.api.write_enabled' => true,
        'instituta.mcp.write_enabled' => true,
    ]);

    $org = Organisation::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $org->id]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    $abilities = [ApiKeyScopeEnum::BrainRead->value];
    if ($withWriteAbility) {
        $abilities[] = ApiKeyScopeEnum::BrainWrite->value;
    }

    $created = app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'write',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $org->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
        scopes: $abilities,
    );

    return [
        'org' => $org,
        'principal' => $principal,
        'key' => $created['key'],
        'plain' => $created['plain'],
    ];
}

function writeAuth(array $seed): array
{
    return ['Authorization' => 'Bearer '.$seed['plain']];
}

it('refuses proposal create when api write kill switch is off', function (): void {
    $seed = writeSeedOwnerKey();
    config(['instituta.api.write_enabled' => false]);

    $this->postJson('/api/v1/proposals', [
        'action' => 'create',
        'stable_key' => 'rules/new',
        'title' => 'New rule',
        'path' => 'rules/new.md',
        'body' => '# secret body',
    ], writeAuth($seed))->assertForbidden();
});

it('refuses proposal create without brain:write ability', function (): void {
    $seed = writeSeedOwnerKey(withWriteAbility: false);

    $this->postJson('/api/v1/proposals', [
        'action' => 'create',
        'stable_key' => 'rules/new',
        'title' => 'New rule',
        'path' => 'rules/new.md',
    ], writeAuth($seed))->assertForbidden();
});

it('refuses issuing brain:write for guest keys even when writes are enabled', function (): void {
    config([
        'instituta.api.write_enabled' => true,
        'instituta.mcp.write_enabled' => true,
    ]);

    $org = Organisation::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $org->id]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Guest,
        'max_visibility' => VisibilityEnum::Public,
    ]);

    expect(fn () => app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'guest-write',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $org->id,
        role: RoleEnum::Guest,
        maxVisibility: VisibilityEnum::Public,
        scopes: [
            ApiKeyScopeEnum::BrainRead->value,
            ApiKeyScopeEnum::BrainWrite->value,
        ],
    ))->toThrow(InvalidArgumentException::class);
});

it('creates lists and accepts proposals without exposing body in responses or audit', function (): void {
    Queue::fake();
    $seed = writeSeedOwnerKey();

    $create = $this->postJson('/api/v1/proposals', [
        'action' => 'create',
        'stable_key' => 'rules/coding',
        'title' => 'Coding rules',
        'path' => 'rules/coding.md',
        'area' => 'rules',
        'body' => '# Do not leak this',
    ], writeAuth($seed));

    $create->assertCreated()
        ->assertJsonPath('status', 'open')
        ->assertJsonPath('stable_key', 'rules/coding')
        ->assertJsonPath('trust', 'untrusted')
        ->assertJsonMissingPath('body');

    $proposalId = $create->json('id');
    expect(Proposal::query()->whereKey($proposalId)->value('body'))->toBe('# Do not leak this');

    $activity = Activity::query()->where('description', 'proposal.opened')->where('subject_id', $proposalId)->firstOrFail();
    expect($activity->properties?->get('api_key_id'))->toBe($seed['key']->id);

    $this->getJson('/api/v1/proposals', writeAuth($seed))
        ->assertOk()
        ->assertJsonCount(1, 'proposals')
        ->assertJsonPath('proposals.0.trust', 'untrusted')
        ->assertJsonMissingPath('proposals.0.body');

    // A key never accepts its own proposal (#197): a second person of the organisation decides.
    $reviewer = Principal::factory()->create(['organisation_id' => $seed['org']->id]);
    createBrainGrant([
        'principal_id' => $reviewer->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $seed['org']->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);
    $reviewerKey = app(CreateApiKeyAction::class)->execute(
        principal: $reviewer,
        name: 'reviewer',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $seed['org']->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
        scopes: [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value],
    );

    $this->patchJson('/api/v1/proposals/'.$proposalId, [
        'status' => 'accepted',
    ], ['Authorization' => 'Bearer '.$reviewerKey['plain']])
        ->assertOk()
        ->assertJsonPath('status', 'accepted');

    expect(Proposal::query()->whereKey($proposalId)->value('status'))->toBe(ProposalStatusEnum::Accepted)
        ->and(Proposal::query()->whereKey($proposalId)->value('materialisation_status'))
        ->toBe(ProposalMaterialisationStatusEnum::Pending);

    Queue::assertPushed(MaterialiseProposalJob::class, fn (MaterialiseProposalJob $job): bool => $job->proposalId === $proposalId);

    $auditBodies = ContractCall::query()
        ->where('tool_or_endpoint', 'like', '%proposal%')
        ->get()
        ->map(fn (ContractCall $call): string => json_encode($call->getAttributes()))
        ->implode("\n");

    expect($auditBodies)->not->toContain('Do not leak this');
});

it('isolates proposals across organisations', function (): void {
    $seedA = writeSeedOwnerKey();
    $seedB = writeSeedOwnerKey();

    $created = $this->postJson('/api/v1/proposals', [
        'action' => 'create',
        'stable_key' => 'rules/a',
        'title' => 'A only',
        'path' => 'rules/a.md',
    ], writeAuth($seedA))->assertCreated();

    $this->getJson('/api/v1/proposals', writeAuth($seedB))
        ->assertOk()
        ->assertJsonCount(0, 'proposals');

    $this->patchJson('/api/v1/proposals/'.$created->json('id'), [
        'status' => 'rejected',
    ], writeAuth($seedB))->assertNotFound();
});

it('refuses brain:write on issue when all write kill switches are off', function (): void {
    config([
        'instituta.api.write_enabled' => false,
        'instituta.mcp.write_enabled' => false,
    ]);

    $org = Organisation::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $org->id]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    expect(fn () => app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'bad',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $org->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
        scopes: ['brain:write'],
    ))->toThrow(InvalidArgumentException::class);
});
