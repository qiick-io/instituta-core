<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Data\RejectedOptionData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\ProposeBrainChangeData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\Organisation;
use App\Models\RejectedOption;
use App\Models\Source;
use App\Models\User;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Mcp\Enums\ProtocolVersion;

const REJECTED_OPTIONS_YAML = <<<'YAML'
rejected_options:
  - key: agent-approves-alone
    option: Let an agent approve low-risk changes without a person
    reason: A misled agent could then change what other agents follow
    reconsider_when: Measured data shows no wrong approval in a long pilot
    aliases: [auto-approval, approvazione automatica]
  - key: weekly-digest
    option: Send one weekly digest instead of a review queue
    reason: Reviews would wait a week
    reopened_by: decisions/digest-after-all.md

YAML;

beforeEach(function (): void {
    config(['instituta.mcp.enabled' => true]);
    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create();
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $this->vault = storage_path('framework/testing/rejected-options-'.uniqid());
    File::ensureDirectoryExists($this->vault.'/decisions');
});

afterEach(function (): void {
    File::deleteDirectory($this->vault);
});

function rejectedOptionsDecision(string $frontmatter, string $text = 'People approve every change.'): string
{
    return "---\ntype: decision\narea: approvals\n{$frontmatter}---\n\n# Approvals\n\n{$text}\n";
}

function rejectedOptionsSync(): Source
{
    $source = Source::query()->where('organisation_id', test()->organisation->id)->where('name', 'Decisions')->first()
        ?? app(SourceRegistryService::class)->add(test()->organisation, 'Decisions', SourceProviderEnum::Local, localPath: test()->vault, isShared: true);
    app(SourceSyncService::class)->sync($source->fresh());

    return $source;
}

function rejectedOptionsKey(VisibilityEnum $visibility, array $scopes = [ApiKeyScopeEnum::BrainRead->value]): string
{
    return app(CreateApiKeyAction::class)->execute(
        principal: test()->principal,
        name: 'rejected options',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: test()->organisation->id,
        role: RoleEnum::Owner,
        maxVisibility: $visibility,
        scopes: $scopes,
    )['plain'];
}

/** @param  array<string, mixed>  $arguments */
function rejectedOptionsPropose(string $key, array $arguments): TestResponse
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'instituta_propose', 'arguments' => $arguments],
    ], [
        'Authorization' => 'Bearer '.$key,
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
    ])->assertOk();
}

function acceptRejectedOptionsProposal(string $proposalId): void
{
    test()->actingAs(test()->owner)->patch(route('review.proposals.update', $proposalId), ['status' => 'accepted'])
        ->assertRedirect(route('review.proposals.show', $proposalId))->assertSessionDoesntHaveErrors();
}

it('normalises a valid list and refuses a malformed one as a whole', function (mixed $options, ?string $error): void {
    if ($error !== null) {
        expect(fn () => RejectedOptionData::listFrom($options))->toThrow(InvalidArgumentException::class, $error);

        return;
    }

    expect(array_map(static fn (RejectedOptionData $option): array => $option->toArray(), RejectedOptionData::listFrom($options)))->toBe([
        ['key' => 'keep-it', 'option' => 'Keep the old flow', 'reason' => 'It was slower', 'aliases' => ['old flow']],
    ]);
})->with([
    'valid, trimmed, duplicate alias' => [[['key' => 'keep-it', 'option' => ' Keep the old flow ', 'reason' => 'It was slower', 'aliases' => ['old flow', 'old flow']]], null],
    'not a list' => [['key' => 'keep-it'], 'must be a list'],
    'too many options' => [array_fill(0, 21, ['key' => 'a', 'option' => 'b', 'reason' => 'c']), 'must be a list'],
    'unknown field' => [[['key' => 'a', 'option' => 'b', 'reason' => 'c', 'chosen' => true]], 'accepts only'],
    'missing reason' => [[['key' => 'a', 'option' => 'b']], 'needs option and reason'],
    'key not a slug' => [[['key' => 'Keep It', 'option' => 'b', 'reason' => 'c']], 'lowercase slug'],
    'duplicate key' => [[['key' => 'a', 'option' => 'b', 'reason' => 'c'], ['key' => 'a', 'option' => 'd', 'reason' => 'e']], 'lowercase slug'],
    'option too long' => [[['key' => 'a', 'option' => str_repeat('b', 201), 'reason' => 'c']], 'option must be text'],
    'reason too long' => [[['key' => 'a', 'option' => 'b', 'reason' => str_repeat('c', 401)]], 'reason must be text'],
    'too many aliases' => [[['key' => 'a', 'option' => 'b', 'reason' => 'c', 'aliases' => array_map(strval(...), range(1, 11))]], 'aliases must be a list'],
    'empty alias' => [[['key' => 'a', 'option' => 'b', 'reason' => 'c', 'aliases' => ['']]], 'alias must be text'],
]);

it('indexes the rejected options of a synced decision and replaces them on the next sync', function (): void {
    File::put($this->vault.'/decisions/approvals.md', rejectedOptionsDecision(REJECTED_OPTIONS_YAML));
    $source = rejectedOptionsSync();

    $options = RejectedOption::query()->orderBy('option_key')->get();
    expect($options)->toHaveCount(2)
        ->and($options[0]->only(['option_key', 'option', 'reason', 'reconsider_when', 'aliases', 'reopened_by', 'source_id']))->toBe([
            'option_key' => 'agent-approves-alone',
            'option' => 'Let an agent approve low-risk changes without a person',
            'reason' => 'A misled agent could then change what other agents follow',
            'reconsider_when' => 'Measured data shows no wrong approval in a long pilot',
            'aliases' => ['auto-approval', 'approvazione automatica'],
            'reopened_by' => null,
            'source_id' => $source->id,
        ])
        ->and($options[1]->reopened_by)->toBe('decisions/digest-after-all.md');

    File::put($this->vault.'/decisions/approvals.md', rejectedOptionsDecision("rejected_options:\n  - {key: weekly-digest, option: A weekly digest, reason: Too slow}\n"));
    rejectedOptionsSync();
    expect(RejectedOption::query()->pluck('option', 'option_key')->all())->toBe(['weekly-digest' => 'A weekly digest']);

    File::delete($this->vault.'/decisions/approvals.md');
    rejectedOptionsSync();
    $this->assertDatabaseEmpty('rejected_options');
});

it('keeps syncing a malformed list, stores no option and reports it to owners who can read the decision', function (): void {
    File::put($this->vault.'/decisions/approvals.md', rejectedOptionsDecision("rejected_options:\n  - key: Not A Slug\n    option: Something\n    reason: Because\n"));
    File::put($this->vault.'/decisions/hidden.md', "---\ntype: decision\nvisibility: restricted\nrejected_options: just text\n---\n\n# Hidden\n\nSecret choice.\n");
    File::put($this->vault.'/decisions/note.md', "---\ntype: note\n".REJECTED_OPTIONS_YAML."---\n\n# Note\n\nA note.\n");
    File::put($this->vault.'/decisions/valid.md', rejectedOptionsDecision(REJECTED_OPTIONS_YAML));
    rejectedOptionsSync();

    expect(Item::query()->count())->toBe(4)
        ->and(RejectedOption::query()->pluck('item_id')->unique()->all())->toBe([Item::query()->where('path', 'decisions/valid.md')->sole()->id]);
    $invalidPaths = fn (VisibilityEnum $visibility): array => collect($this->getJson('/api/v1/health/brain', ['Authorization' => 'Bearer '.rejectedOptionsKey($visibility)])
        ->assertOk()->json('issues'))->where('code', 'invalid_rejected_options')->pluck('path')->sort()->values()->all();

    expect($invalidPaths(VisibilityEnum::Restricted))->toBe(['decisions/approvals.md', 'decisions/hidden.md', 'decisions/note.md'])
        ->and($invalidPaths(VisibilityEnum::Internal))->toBe(['decisions/approvals.md', 'decisions/note.md']);
});

it('stores rejected options of a native decision through create, update and restore', function (): void {
    $this->organisation->forceFill(['native_publish_mode' => 'always_review'])->save();
    app(ProvisionNativeSourceAction::class)->execute($this->organisation, $this->owner)
        ->forceFill(['maximum_trust_level' => 'authoritative', 'trust_level' => 'authoritative'])->save();
    $key = rejectedOptionsKey(VisibilityEnum::Internal, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value, ApiKeyScopeEnum::BrainPublish->value]);
    $options = [['key' => 'agent-approves-alone', 'option' => 'Let an agent approve alone', 'reason' => 'Agents can be misled', 'aliases' => ['auto-approval']]];
    $decision = [
        'action' => 'create', 'target' => 'native', 'title' => 'Approvals', 'path' => 'decisions/approvals.md',
        'type' => 'decision', 'trust' => 'authoritative', 'body' => "# Approvals\n\nPeople approve every change.", 'rejected_options' => $options,
    ];

    $created = rejectedOptionsPropose($key, $decision)->assertJsonPath('result.structuredContent.status', 'open')->json('result.structuredContent.id');
    $this->actingAs($this->owner)->get(route('review.proposals.show', $created))
        ->assertInertia(fn (Assert $page) => $page->where('endsLessonApprovals', false)->etc());
    acceptRejectedOptionsProposal($created);
    $item = Item::query()->sole();
    $original = ItemRevision::query()->sole();
    expect($item->frontmatter)->toBe(['rejected_options' => $options])
        ->and(json_decode((string) $original->metadata['item']['frontmatter'], true))->toBe(['rejected_options' => $options])
        ->and(RejectedOption::query()->sole()->only(['item_id', 'option_key', 'aliases']))->toBe(['item_id' => $item->id, 'option_key' => 'agent-approves-alone', 'aliases' => ['auto-approval']]);

    $update = [
        'action' => 'update', 'title' => $item->title, 'path' => $item->path, 'stable_key' => $item->stable_key, 'source_id' => $item->source_id,
        'base_revision_id' => $original->id, 'base_content_hash' => $item->content_hash, 'body' => "# Approvals\n\nPeople approve every change, also small ones.",
    ];
    rejectedOptionsPropose($key, [...Arr::except($update, ['body', 'base_content_hash']), 'rejected_options' => []])->assertJsonPath('result.isError', true);
    $updated = rejectedOptionsPropose($key, $update)->json('result.structuredContent.id');
    $this->get(route('review.proposals.show', $updated))->assertInertia(fn (Assert $page) => $page->where('endsLessonApprovals', true)->etc());
    acceptRejectedOptionsProposal($updated);
    expect(RejectedOption::query()->sole()->item_id)->toBe($item->id);

    $kept = ItemRevision::query()->latest('revision_generation')->firstOrFail();
    acceptRejectedOptionsProposal(rejectedOptionsPropose($key, [...$update, 'base_revision_id' => $kept->id, 'base_content_hash' => $item->refresh()->content_hash, 'rejected_options' => []])
        ->json('result.structuredContent.id'));
    expect($item->refresh()->frontmatter)->toBeNull();
    $this->assertDatabaseEmpty('rejected_options');

    $cleared = ItemRevision::query()->latest('revision_generation')->firstOrFail();
    acceptRejectedOptionsProposal(rejectedOptionsPropose($key, [
        ...Arr::except($update, ['body', 'base_content_hash']), 'action' => 'restore', 'base_revision_id' => $cleared->id, 'restore_revision_id' => $original->id,
    ])->json('result.structuredContent.id'));
    expect($item->refresh()->frontmatter)->toBe(['rejected_options' => $options])
        ->and(RejectedOption::query()->count())->toBe(1);
});

it('refuses rejected options outside a native decision or in a malformed or unsafe list', function (array $invalid, string $error): void {
    app(ProvisionNativeSourceAction::class)->execute($this->organisation, $this->owner)
        ->forceFill(['maximum_trust_level' => 'authoritative', 'trust_level' => 'authoritative'])->save();
    $key = rejectedOptionsKey(VisibilityEnum::Internal, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value, ApiKeyScopeEnum::BrainPublish->value]);

    rejectedOptionsPropose($key, [
        'action' => 'create', 'target' => 'native', 'title' => 'Approvals', 'path' => 'decisions/approvals.md',
        'type' => 'decision', 'trust' => 'authoritative', 'body' => "# Approvals\n\nPeople approve every change.",
        'rejected_options' => [['key' => 'alone', 'option' => 'Approve alone', 'reason' => 'Risky']],
        ...$invalid,
    ])->assertJsonPath('result.isError', true)->assertJsonPath('result.content.0.text', fn (string $text): bool => str_contains($text, $error));

    $this->assertDatabaseEmpty('proposals');
})->with([
    'rule' => [['type' => 'rule'], 'native decision'],
    'untyped note' => [['type' => null, 'trust' => null], 'native decision'],
    'malformed' => [['rejected_options' => [['key' => 'alone', 'option' => 'Approve alone']]], 'needs option and reason'],
    'secret' => [['rejected_options' => [['key' => 'alone', 'option' => 'Approve alone', 'reason' => '-----BEGIN PRIVATE KEY-----']]], ''],
]);

it('keeps the batch retry digest of a document without rejected options unchanged', function (): void {
    expect(json_encode(ProposeBrainChangeData::fromInput(['action' => 'create', 'target' => 'native', 'title' => 'Notes', 'path' => 'notes.md', 'body' => 'Notes.'])))
        ->not->toContain('rejectedOptions');
});
