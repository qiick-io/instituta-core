<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\UpdateProposalStatusAction;
use App\Brain\Enums\PrincipalTypeEnum;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\UpdateProposalStatusData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalStatusEnum;
use App\Exceptions\ContractException;
use App\Jobs\MaterialiseProposalJob;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\BrainRequestScopeService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Enums\ProtocolVersion;

/**
 * Accepting a write proposal is a human decision (#197).
 */
beforeEach(function (): void {
    Queue::fake();
    config(['instituta.mcp.enabled' => true]);
    $this->organisation = Organisation::factory()->create();
    Source::factory()->for($this->organisation)->create();
});

/**
 * An owner-grant principal of the given type with a brain:write key.
 *
 * @return array{principal: Principal, key: ApiKey, plain: string}
 */
function acceptanceKey(Organisation $organisation, PrincipalTypeEnum $type): array
{
    $ownerPrincipal = $type === PrincipalTypeEnum::Person ? null : app(GrantOrganisationAccessAction::class)
        ->execute(User::factory()->create(), $organisation, RoleEnum::Owner);
    $principal = Principal::factory()->create([
        'organisation_id' => $organisation->id,
        'type' => $type,
        'user_id' => $type === PrincipalTypeEnum::Person ? User::factory() : null,
        'owner_principal_id' => $ownerPrincipal?->id]);

    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted]);

    $created = app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: $type->value.' key',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $organisation->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
        scopes: [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value],
        expiresAt: now()->addDay());

    return ['principal' => $principal, 'key' => $created['key'], 'plain' => $created['plain']];
}

/**
 * Opens a proposal over REST with the given key and returns its id.
 */
function openProposalWith(string $plainKey): string
{
    return test()->postJson('/api/v1/proposals', [
        'action' => 'create',
        'stable_key' => 'rules/naming',
        'title' => 'Naming rule',
        'path' => 'rules/naming.md',
        'body' => '# Naming'], ['Authorization' => 'Bearer '.$plainKey])->assertCreated()->json('id');
}

function decideOverRest(string $proposalId, string $plainKey, string $status): TestResponse
{
    return test()->patchJson('/api/v1/proposals/'.$proposalId, ['status' => $status], ['Authorization' => 'Bearer '.$plainKey]);
}

it('keeps decisions off MCP', function (): void {
    $author = acceptanceKey($this->organisation, PrincipalTypeEnum::Person);
    $proposalId = openProposalWith($author['plain']);

    $otherPerson = acceptanceKey($this->organisation, PrincipalTypeEnum::Person);
    $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'instituta_update_proposal',
            'arguments' => ['id' => $proposalId, 'status' => 'accepted']]], [
                'Authorization' => 'Bearer '.$otherPerson['plain'],
                'Accept' => 'application/json, text/event-stream',
                'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25'])->assertBadRequest()->assertJsonPath('error.code', -32602);

    expect(Proposal::query()->findOrFail($proposalId)->status)->toBe(ProposalStatusEnum::Open);
    Queue::assertNotPushed(MaterialiseProposalJob::class);
});

it('refuses key and agent perimeters at the decision action even with a human session', function (ProposalStatusEnum $status): void {
    $author = acceptanceKey($this->organisation, PrincipalTypeEnum::Agent);
    $reviewer = acceptanceKey($this->organisation, PrincipalTypeEnum::Person);
    $proposalId = openProposalWith($author['plain']);
    $proposal = Proposal::query()->findOrFail($proposalId);
    $scopes = app(BrainRequestScopeService::class);
    $keyPerimeter = $scopes->fromApiKey($reviewer['key']);
    $humanPerimeter = $scopes->forScope($reviewer['principal'], ScopeTypeEnum::Organisation, $this->organisation->id);
    $user = $reviewer['principal']->user;
    $this->actingAs($user);

    foreach ([$keyPerimeter, $humanPerimeter->forAgent()] as $requestPerimeter) {
        expect(fn () => app(UpdateProposalStatusAction::class)->execute(
            $requestPerimeter, $proposal, new UpdateProposalStatusData($status), $user))
            ->toThrow(fn (ContractException $exception) => expect($exception->errorCode)->toBe(ContractErrorCodeEnum::Forbidden));
    }

    expect($proposal->refresh()->status)->toBe(ProposalStatusEnum::Open);
    Queue::assertNotPushed(MaterialiseProposalJob::class);
})->with([ProposalStatusEnum::Accepted, ProposalStatusEnum::Rejected]);

it('refuses every owner key both decisions before looking up the proposal', function (PrincipalTypeEnum $type): void {
    $author = acceptanceKey($this->organisation, PrincipalTypeEnum::Person);
    $decider = acceptanceKey($this->organisation, $type);

    $proposalId = openProposalWith($author['plain']);
    foreach (['accepted', 'rejected'] as $status) {
        decideOverRest($proposalId, $decider['plain'], $status)->assertForbidden()->assertJsonPath('error', 'forbidden');
        decideOverRest('missing-proposal', $decider['plain'], $status)->assertForbidden()->assertJsonPath('error', 'forbidden');
        decideOverRest($proposalId, $author['plain'], $status)->assertForbidden()->assertJsonPath('error', 'forbidden');
    }

    expect(Proposal::query()->findOrFail($proposalId)->status)->toBe(ProposalStatusEnum::Open);
    Queue::assertNotPushed(MaterialiseProposalJob::class);
})->with([PrincipalTypeEnum::Person, PrincipalTypeEnum::Agent, PrincipalTypeEnum::Service]);

it('has no install-wide override that lets agent keys accept (item 250)', function (): void {
    expect(config('instituta.proposals'))->toBeNull();
});

it('lets a signed-in reviewer decide an agent proposal in the web UI', function (ProposalStatusEnum $status): void {
    $agent = acceptanceKey($this->organisation, PrincipalTypeEnum::Agent);
    $proposalId = openProposalWith($agent['plain']);

    $this->actingAs($agent['principal']->ownerPrincipal->user)
        ->patch(route('review.proposals.update', $proposalId), ['status' => $status->value])
        ->assertRedirect(route('review.proposals.show', $proposalId));

    expect(Proposal::query()->findOrFail($proposalId)->status)->toBe($status);
})->with([ProposalStatusEnum::Accepted, ProposalStatusEnum::Rejected]);
