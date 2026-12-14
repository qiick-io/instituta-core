<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Exceptions\ApiKeyScopeException;
use App\Jobs\MaterialiseProposalJob;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\ContractCall;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Illuminate\Support\Facades\Queue;

/**
 * @return array{org: Organisation, principal: Principal, key: ApiKey, plain: string}
 */
function writeSeedOwnerKey(bool $withWriteAbility = true): array
{
    $org = Organisation::factory()->create();
    Source::factory()->for($org)->create();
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

it('refuses proposal create without brain:write ability', function (): void {
    $seed = writeSeedOwnerKey(withWriteAbility: false);

    $this->postJson('/api/v1/proposals', [
        'action' => 'create',
        'stable_key' => 'rules/new',
        'title' => 'New rule',
        'path' => 'rules/new.md',
        'body' => '# secret body',
    ], writeAuth($seed))
        ->assertForbidden()
        ->assertJsonPath('error', 'ability_missing');
});

it('refuses issuing brain:write for guest keys', function (): void {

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
    ))->toThrow(ApiKeyScopeException::class);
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

    $reviewer = Principal::factory()->create(['organisation_id' => $seed['org']->id]);
    createBrainGrant([
        'principal_id' => $reviewer->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $seed['org']->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);
    $this->actingAs($reviewer->user)
        ->patch(route('review.proposals.update', $proposalId), ['status' => 'accepted'])
        ->assertRedirect(route('review.proposals.show', $proposalId));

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
    ], writeAuth($seedB))->assertForbidden();
});

it('refuses sensitive Git proposal fields without storing or echoing matched values', function (string $field, string $sensitive): void {
    $seed = writeSeedOwnerKey();
    $source = Source::factory()->for($seed['org'])->github()->create();
    app(SettingsRepositoryService::class)->setMany([
        SettingsRepositoryService::INGEST_DENYLIST => ['private feature codename', 'Ｄémo confidentiel'],
    ]);
    $payload = [
        'action' => $field === 'frontmatter' ? 'update' : 'create',
        'stable_key' => 'rules/clean',
        'title' => 'Proposed change',
        'path' => 'rules/clean.md',
        'body' => '# Clean',
        'source_id' => $source->id,
    ];
    $payload[$field] = $field === 'frontmatter' ? ['summary' => $sensitive] : $sensitive;

    $response = $this->postJson('/api/v1/proposals', $payload, writeAuth($seed))
        ->assertUnprocessable()
        ->assertJsonPath('error', 'invalid_change');

    expect($response->getContent())->not->toContain($sensitive)
        ->and(Proposal::query()->exists())->toBeFalse()
        ->and(Activity::query()->where('description', 'proposal.opened')->exists())->toBeFalse();
})->with([
    'body secret' => ['body', '-----BEGIN PRIVATE KEY-----'],
    'title personal data' => ['title', 'review-fixture@contacts.localhost'],
    'frontmatter personal data' => ['frontmatter', 'review-fixture@contacts.localhost'],
    'frontmatter secret on its own line' => ['frontmatter', "Description\nCLIENT_SECRET=placeholder"],
    'body denylist hit' => ['body', 'Private Feature Codename'],
    'percent-encoded denylist hit' => ['body', 'Private%2520Feature%2520Codename'],
    'zero-width denylist hit' => ['body', "Private\u{200B} Feature Codename"],
    'compatibility-normalised denylist hit' => ['title', 'Ｐｒｉｖａｔｅ Ｆｅａｔｕｒｅ Ｃｏｄｅｎａｍｅ'],
    'invisible variation selector in denylist hit' => ['frontmatter', "Private Feature Code\u{FE0F}name"],
    'Unicode denylist setting' => ['body', 'DÉMO CONFIDENTIEL'],
    'percent-encoded PEM header' => ['body', '-----BEGIN PRIVATE%20KEY-----'],
    'zero-width PEM header' => ['body', "-----BEGIN\u{2060} PRIVATE KEY-----"],
    'combined encodings in PEM header' => ['body', '－－－－－ＢＥＧＩＮ%E2%80%8B%2520PRIVATE%20KEY－－－－－'],
    'percent-encoded personal data' => ['body', 'review-fixture%40contacts.localhost'],
    'decoded null byte' => ['body', 'Text%00with a null byte'],
    'decoded invalid UTF-8' => ['body', 'Text%FFwith an invalid byte'],
    'input beyond the decode limit' => ['body', 'Private%25252520Feature%25252520Codename'],
]);

it('preserves clean Markdown after screening its normalised forms', function (): void {
    $seed = writeSeedOwnerKey();
    $body = "# Ｒｅｖｉｅｗ\n\nSee [this page](https://example.test/one%20page).";

    $response = $this->postJson('/api/v1/proposals', [
        'action' => 'create',
        'stable_key' => 'rules/clean-link',
        'title' => 'Clean link',
        'path' => 'rules/clean-link.md',
        'body' => $body,
    ], writeAuth($seed))->assertCreated();

    expect(Proposal::query()->findOrFail($response->json('id'))->body)->toBe($body);
});

it('refuses brain:write when the issuer cannot propose Brain changes', function (): void {
    $org = Organisation::factory()->create();
    $guestUser = User::factory()->create();
    $guestPrincipal = Principal::factory()->create([
        'organisation_id' => $org->id,
        'user_id' => $guestUser->id,
        'type' => Principal::HUMAN_TYPE,
    ]);
    createBrainGrant([
        'principal_id' => $guestPrincipal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Guest,
        'max_visibility' => VisibilityEnum::Public,
    ]);

    $agent = Principal::factory()->create(['organisation_id' => $org->id]);
    createBrainGrant([
        'principal_id' => $agent->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Internal,
    ]);

    expect(fn () => app(CreateApiKeyAction::class)->execute(
        principal: $agent,
        name: 'bad',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $org->id,
        role: RoleEnum::Member,
        maxVisibility: VisibilityEnum::Internal,
        scopes: [ApiKeyScopeEnum::BrainWrite->value],
        createdBy: $guestUser,
    ))->toThrow(ApiKeyScopeException::class, 'Only users who can propose Brain changes may issue brain:write keys.');
});
