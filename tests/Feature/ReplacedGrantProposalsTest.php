<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\LinkReplacedOAuthGrantsAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\ReviewDecisionEntry;
use App\Models\ReviewDecisionSet;
use App\Models\User;
use App\Services\AgentLessonService;
use App\Services\Mcp\McpOAuthGrantService;
use App\Services\SessionPerimeterService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\McpOAuth\Data\ConsentDecisionData;
use Qiick\McpOAuth\Data\GrantBindingData;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;
use Tests\Support\LessonEvidenceFixture;

require_once __DIR__.'/../Support/gap-review-helpers.php';

/** A person approves the same connected app again: the new grant takes over its open proposals. A revocation stops them. */
beforeEach(function (): void {
    config(['instituta.mcp.enabled' => true]);
    $this->withoutVite();
    $this->organisation = Organisation::factory()->create(['native_publish_mode' => 'always_review']);
    $this->product = Product::factory()->for(Company::factory()->for($this->organisation))->create();
    $this->owner = User::factory()->create();
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $native = app(ProvisionNativeSourceAction::class)->execute($this->product, $this->owner);
    app(ProvisionNativeSourceAction::class)->execute($this->organisation, $this->owner);
    app(SettingsContract::class)->set([AgentLessonService::CAPTURE_ENABLED => true], ScopeRef::of('product', $this->product->id, $this->organisation->id));
    $this->evidence = LessonEvidenceFixture::create($native);
    $this->plain = gapKey();
    $this->clientId = (string) Str::uuid();
});

/** Stores the newest key as the grant that an approval of the app creates, binding included. */
function appGrant(?string $clientId = null): ApiKey
{
    $key = ApiKey::query()->latest('id')->firstOrFail();
    $key->forceFill(['name' => 'MCP OAuth: Agent', 'oauth_client_id' => $clientId ?? test()->clientId, 'credential_kind' => CredentialKindEnum::OauthGrant->value])->save();
    DB::table(GrantBindingData::TABLE)->insert([
        'grant_id' => $key->id, 'client_id' => $key->oauth_client_id, 'user_identifier' => (string) $key->created_by, 'passport_binding_key' => $key->id,
        'organisation_id' => $key->organisation_id, 'principal_id' => $key->owner_principal_id, 'ceiling_principal_id' => $key->ceiling_principal_id,
        'ceiling_version' => $key->ceiling_version, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $key;
}

/** The person approves the app again, as the consent page does once the new credential is issued. @param list<string>|null $scopes */
function approveAgain(?array $scopes = null, ?User $person = null, ?string $clientId = null): ApiKey
{
    test()->travel(1)->minutes();
    gapKey($person, $scopes);
    $key = appGrant($clientId);
    $decision = new ConsentDecisionData($key->oauth_client_id, (string) $key->created_by, 'https://client.example.com/callback', $key->scopes, null, [], false, organisationId: $key->organisation_id);
    $grants = app(McpOAuthGrantService::class);
    (fn () => $this->pendingCredentials[$decision] = $key)->call($grants);
    $grants->replace($decision);

    return $key;
}

/** As if the grants were replaced before the link existed. */
function forgetLinks(): void
{
    DB::table('api_keys')->update(['replaced_by_api_key_id' => null]);
}

function grantLesson(string $takeaway = 'Include the condition.'): Proposal
{
    $id = gapMcp('tools/call', ['name' => 'instituta_propose', 'arguments' => [
        'kind' => 'lesson', 'product_id' => test()->product->id, 'evidence' => [test()->evidence], 'activity_type' => 'support', 'outcome_kind' => 'mistake',
        'situation' => 'A return reply was drafted.', 'what_happened' => 'The draft omitted a condition.', 'takeaway' => $takeaway,
        'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'),
    ]])->assertJsonPath('result.structuredContent.status', 'open')->json('result.structuredContent.id');

    return Proposal::query()->findOrFail($id);
}

function grantReviewer(): void
{
    app('request')->attributes->remove('instituta.api_key');
    test()->actingAs(test()->owner)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'product', SessionPerimeterService::SESSION_SCOPE_ID => test()->product->id,
    ]);
}

/** Selects the lesson under Review and returns the set, or null when it was refused. */
function selectLesson(Proposal $lesson, string $decision = 'approve'): ?ReviewDecisionSet
{
    grantReviewer();
    test()->from(route('review.proposals.index'))->post(route('review.decisions.store'), ['decision' => $decision, 'proposal_ids' => [$lesson->id]]);

    return ReviewDecisionSet::query()->latest('id')->first();
}

function confirmLesson(ReviewDecisionSet $set): TestResponse
{
    grantReviewer();
    $entry = $set->entries()->sole();

    return test()->from(route('review.decisions.show', $set))->post(route('review.decisions.confirm', $set), [
        'entry_ids' => [$entry->id],
        'lesson_answers' => $entry->decision->value === 'approve' ? [['entry_id' => $entry->id, 'is_removing_check' => false, 'note' => null]] : [],
    ]);
}

it('approves the drafts of a grant that the same person replaced, however often', function (): void {
    $lesson = grantLesson();
    $first = appGrant();
    approveAgain();
    $live = approveAgain();

    expect($first->refresh()->replaced_by_api_key_id)->toBe($live->id)->and($first->revoked_at)->not->toBeNull();

    // The agent's list and the web agree before anyone tries.
    $this->plain = gapKey();
    expect(gapTool('instituta_reviews', ['type' => 'lesson'])['lessons'][0])->toMatchArray(['proposal_id' => $lesson->id, 'can_approve' => true, 'blocked_reason' => null]);
    grantReviewer();
    $this->get(route('review.proposals.show', $lesson))->assertInertia(fn (Assert $page) => $page->where('proposerRefusal', null)->where('lessonApprovalBlock', null));

    confirmLesson(selectLesson($lesson))->assertSessionHasNoErrors();
    expect(ReviewDecisionEntry::query()->sole()->result->value)->toBe('applied')
        ->and($lesson->refresh()->status)->toBe(ProposalStatusEnum::Accepted)
        // The record still names the grant that proposed it.
        ->and($lesson->api_key_id)->toBe($first->id);
});

it('stops the drafts and says why when no live grant with the needed access took over', function (Closure $lose, string $reason): void {
    $lesson = grantLesson();
    $grant = appGrant();
    $lose($grant);

    $this->plain = gapKey(overrides: ['name' => 'reviewer']);
    expect(gapTool('instituta_reviews', ['type' => 'lesson'])['lessons'][0])->toMatchArray(['can_approve' => false, 'blocked_reason' => $reason]);

    expect(selectLesson($lesson))->toBeNull();
    $this->get(route('review.proposals.show', $lesson))->assertInertia(fn (Assert $page) => $page
        ->where('proposerRefusal.block', $reason)->where('proposerRefusal.key.name', 'MCP OAuth: Agent')->where('lessonApprovalBlock', $reason));

    confirmLesson(selectLesson($lesson, 'reject'))->assertSessionHasNoErrors();
    expect($lesson->refresh()->status)->toBe(ProposalStatusEnum::Rejected);
})->with([
    'revoked by the person' => [fn (ApiKey $grant) => app(McpOAuthGrantService::class)->revoke($grant->id, null, RevocationReasonEnum::User), 'proposer_key_revoked'],
    'revoked, then the app approved again' => [function (ApiKey $grant): void {
        app(McpOAuthGrantService::class)->revoke($grant->id, null, RevocationReasonEnum::User);
        approveAgain();
    }, 'proposer_key_revoked'],
    'replaced, then the new grant revoked' => [fn () => app(McpOAuthGrantService::class)->revoke(approveAgain()->id, null, RevocationReasonEnum::Reuse), 'proposer_key_revoked'],
    'replaced, then the old grant revoked for reuse' => [function (ApiKey $grant): void {
        approveAgain();
        app(McpOAuthGrantService::class)->revoke($grant->id, null, RevocationReasonEnum::Reuse);
        app(LinkReplacedOAuthGrantsAction::class)->execute();
    }, 'proposer_key_revoked'],
    'replaced, then the old grant revoked by the person' => [function (ApiKey $grant): void {
        approveAgain();
        app(McpOAuthGrantService::class)->revoke($grant->id, null, RevocationReasonEnum::User);
    }, 'proposer_key_revoked'],
    'replaced, then the old grant revoked before the upgrade linked it' => [function (ApiKey $grant): void {
        approveAgain();
        forgetLinks();
        app(McpOAuthGrantService::class)->revoke($grant->id, null, RevocationReasonEnum::User);
        app(LinkReplacedOAuthGrantsAction::class)->execute();
    }, 'proposer_key_revoked'],
    'replaced without write access' => [fn () => approveAgain(['brain:read']), 'proposer_key_replaced'],
    'replaced before the upgrade linked it' => [function (): void {
        approveAgain();
        forgetLinks();
    }, 'proposer_key_replaced'],
    'expired' => [fn (ApiKey $grant) => $grant->forceFill(['expires_at' => now()->subMinute()])->save(), 'proposer_key_expired'],
]);

it('records and shows which key stopped an approval that was already confirmed', function (): void {
    $lesson = grantLesson();
    $grant = appGrant();
    $set = selectLesson($lesson);
    // An entry stored as a plain refusal, before the reason was recorded.
    $set->entries()->update(['result' => 'failed', 'reason' => 'forbidden']);
    $set->forceFill(['state' => 'confirmed', 'confirmed_at' => now()])->save();
    approveAgain();
    forgetLinks();

    grantReviewer();
    $this->get(route('review.decisions.show', $set))->assertInertia(fn (Assert $page) => $page
        ->where('decisionSet.entries.0.reason', 'proposer_key_replaced')
        ->where('decisionSet.entries.0.proposer_key.name', 'MCP OAuth: Agent')
        ->where('decisionSet.entries.0.proposer_key.since', $grant->refresh()->revoked_at->toIso8601String()));
});

it('links earlier replacements once on upgrade and leaves every other revocation alone', function (): void {
    $lesson = grantLesson();
    $first = appGrant();
    $second = approveAgain();
    $live = approveAgain();
    // Another app of the same person, and the same app of another person, are lines of their own.
    gapKey();
    $otherApp = appGrant((string) Str::uuid());
    app(McpOAuthGrantService::class)->revoke($otherApp->id, null, RevocationReasonEnum::User);
    $colleague = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($colleague, $this->organisation, RoleEnum::Owner);
    gapKey($colleague);
    $foreign = appGrant();
    forgetLinks();
    expect(selectLesson($lesson))->toBeNull();

    expect(app(LinkReplacedOAuthGrantsAction::class)->execute())->toBe(2)
        ->and(app(LinkReplacedOAuthGrantsAction::class)->execute())->toBe(0)
        ->and($first->refresh()->replaced_by_api_key_id)->toBe($live->id)
        ->and($second->refresh()->replaced_by_api_key_id)->toBe($live->id)
        ->and($otherApp->refresh()->replaced_by_api_key_id)->toBeNull()
        ->and($foreign->refresh()->replaced_by_api_key_id)->toBeNull();
    $entry = Activity::query()->where('event', 'oauth_grant.replacements_linked')->sole();
    expect($entry->properties['open_proposal_ids'])->toBe([$lesson->id])->and($entry->properties['links'])->toHaveCount(2);

    // A colleague can approve too, so the author's own approval is refused for that reason only.
    DB::table('principals')->where('user_id', $colleague->id)->update(['deactivated_at' => now()]);
    confirmLesson(selectLesson($lesson))->assertSessionHasNoErrors();
    expect($lesson->refresh()->status)->toBe(ProposalStatusEnum::Accepted);
});

it('keeps a replaced grant past its retention while a proposal needs it', function (): void {
    $lesson = grantLesson();
    $grant = appGrant();
    approveAgain();
    $grants = app(McpOAuthGrantService::class);

    expect($grants->purgeRevokedBefore(now()->addDay()->toDateTimeImmutable()))->toBe(0);
    $lesson->forceFill(['status' => ProposalStatusEnum::Rejected])->save();
    expect($grants->purgeRevokedBefore(now()->addDay()->toDateTimeImmutable()))->toBe(1)->and($grant->fresh())->toBeNull();
});
