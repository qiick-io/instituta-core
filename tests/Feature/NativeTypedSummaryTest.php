<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\ProposeBrainChangeData;
use App\Enums\ApiKeyScopeEnum;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Mcp\Enums\ProtocolVersion;

beforeEach(function (): void {
    config(['instituta.mcp.enabled' => true]);
    $this->organisation = Organisation::factory()->create();
    $this->organisation->forceFill(['native_publish_mode' => 'always_review'])->save();
    $this->owner = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $this->publisher = app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'rules publisher',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $this->organisation->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Internal,
        scopes: [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value, ApiKeyScopeEnum::BrainPublish->value],
    )['plain'];
    app(ProvisionNativeSourceAction::class)->execute($this->organisation, $this->owner)
        ->forceFill(['maximum_trust_level' => 'authoritative', 'trust_level' => 'authoritative'])->save();
    $this->rule = [
        'action' => 'create', 'target' => 'native', 'title' => 'Review deliveries', 'path' => 'rules/deliveries.md',
        'type' => 'rule', 'trust' => 'authoritative', 'severity' => 'must',
        'summary' => 'Check every delivery against the order before signing.',
        'body' => "# Review deliveries\n\nDeliveries arrive in the morning, and the team that receives them has a checklist.\n\n## Steps\n\nCompare the goods with the order.",
    ];
});

/** @param  array<string, mixed>  $arguments */
function typedSummaryCall(string $key, string $tool, array $arguments): TestResponse
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => $arguments],
    ], [
        'Authorization' => 'Bearer '.$key,
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
    ])->assertOk();
}

function acceptTypedSummaryProposal(string $proposalId): void
{
    test()->actingAs(test()->owner)->patch(route('review.proposals.update', $proposalId), ['status' => 'accepted'])
        ->assertRedirect(route('review.proposals.show', $proposalId))->assertSessionDoesntHaveErrors();
}

it('gives agents the typed summary of a native rule and keeps it through update and restore', function (): void {
    $created = typedSummaryCall($this->publisher, 'instituta_propose', $this->rule)
        ->assertJsonPath('result.structuredContent.status', 'open')
        ->json('result.structuredContent.id');
    expect(Proposal::query()->findOrFail($created)->frontmatter_changes['summary'])->toBe($this->rule['summary']);
    acceptTypedSummaryProposal($created);

    $item = Item::query()->sole();
    $original = ItemRevision::query()->sole();
    expect($item->summary)->toBe($this->rule['summary'])
        ->and($item->frontmatter)->toBe(['summary' => $this->rule['summary']])
        ->and(json_decode((string) $original->metadata['item']['frontmatter'], true))->toBe(['summary' => $this->rule['summary']]);
    typedSummaryCall($this->publisher, 'instituta_context', ['q' => 'review deliveries'])
        ->assertJsonPath('result.structuredContent.rules.0.statement', $this->rule['summary'])
        ->assertJsonPath('result.structuredContent.rules.0.is_truncated', false);

    $update = [
        'action' => 'update', 'title' => $item->title, 'path' => $item->path, 'stable_key' => $item->stable_key, 'source_id' => $item->source_id,
        'base_revision_id' => $original->id, 'base_content_hash' => $item->content_hash, 'body' => "# Review deliveries\n\nA new first paragraph.",
    ];
    typedSummaryCall($this->publisher, 'instituta_propose', [...$update, 'summary' => 'Changed.'])
        ->assertJsonPath('result.isError', true);
    $updated = typedSummaryCall($this->publisher, 'instituta_propose', $update)->json('result.structuredContent.id');
    $this->actingAs($this->owner)->get(route('review.proposals.show', $updated))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('summary.what_changes.fields', fn ($fields): bool => collect($fields)->contains(['field' => 'summary (kept)', 'value' => $this->rule['summary']])));
    acceptTypedSummaryProposal($updated);
    expect($item->refresh()->summary)->toBe($this->rule['summary']);

    $current = ItemRevision::query()->latest('revision_generation')->firstOrFail();
    unset($update['body'], $update['base_content_hash']);
    acceptTypedSummaryProposal(typedSummaryCall($this->publisher, 'instituta_propose', [
        ...$update, 'action' => 'restore', 'base_revision_id' => $current->id, 'restore_revision_id' => $original->id,
    ])->json('result.structuredContent.id'));
    expect($item->refresh()->summary)->toBe($this->rule['summary'])
        ->and($item->frontmatter)->toBe(['summary' => $this->rule['summary']]);
});

it('falls back to the first paragraph without a typed summary', function (): void {
    unset($this->rule['summary']);
    acceptTypedSummaryProposal(typedSummaryCall($this->publisher, 'instituta_propose', $this->rule)->json('result.structuredContent.id'));

    expect(Item::query()->sole())->summary->toBe('Deliveries arrive in the morning, and the team that receives them has a checklist.')
        ->frontmatter->toBeNull();
});

it('accepts a typed summary in a native batch', function (): void {
    $document = array_intersect_key($this->rule, array_flip(['title', 'path', 'body', 'type', 'trust', 'severity', 'summary']));
    typedSummaryCall($this->publisher, 'instituta_propose', ['documents' => [$document]])
        ->assertJsonPath('result.isError', false);

    expect(Proposal::query()->where('path', 'rules/deliveries.md')->sole()->frontmatter_changes['summary'])->toBe($this->rule['summary']);
});

it('refuses a typed summary outside a new rule or decision, too long or unsafe', function (array $invalid): void {
    typedSummaryCall($this->publisher, 'instituta_propose', [...$this->rule, ...$invalid])->assertJsonPath('result.isError', true);

    $this->assertDatabaseEmpty('proposals');
})->with([
    'reference' => [['type' => 'reference', 'trust' => 'reference', 'severity' => null]],
    'untyped note' => [['type' => null, 'trust' => null, 'severity' => null]],
    'blank' => [['summary' => '   ']],
    'empty' => [['summary' => '']],
    'explicit null' => [['summary' => null]],
    'too long' => [['summary' => str_repeat('a', 1001)]],
    'secret' => [['summary' => '-----BEGIN PRIVATE KEY-----']],
    'personal data' => [['summary' => 'Ask test-person@fixture-company.com']],
]);

it('keeps the batch retry digest of a document without a summary unchanged', function (): void {
    $document = ['action' => 'create', 'target' => 'native', 'title' => 'Notes', 'path' => 'notes.md', 'body' => 'Notes.'];

    expect(json_encode(ProposeBrainChangeData::fromInput($document)))->not->toContain('summary')
        ->and(json_encode(ProposeBrainChangeData::fromInput([...$document, 'type' => 'rule', 'summary' => 'Stated.'])))->toContain('"summary":"Stated."');
});
