<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\MaterialiseProposalAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Actions\RemoveSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Jobs\MaterialiseProposalJob;
use App\Models\Company;
use App\Models\GitCredential;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Mcp\Enums\ProtocolVersion;

beforeEach(function (): void {
    config(['instituta.mcp.enabled' => true, 'instituta.ingest.git_allowed_hosts' => 'github.com:443']);
    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $this->plain = app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'proposal writer',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $this->organisation->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Internal,
        scopes: [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value],
    )['plain'];
    $this->native = app(ProvisionNativeSourceAction::class)->execute($this->organisation, $this->owner);
});

/** @param array<string, mixed> $arguments */
function nativeRoutingCall(string $key, array $arguments = []): TestResponse
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'instituta_propose',
            'arguments' => [
                'action' => 'create',
                'title' => 'Meeting notes',
                'path' => 'notes/meeting.md',
                'body' => '# Agenda',
                ...$arguments,
            ],
        ],
    ], [
        'Authorization' => 'Bearer '.$key,
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
    ])->assertOk();
}

it('opens an explicitly native draft without making it eligible for repository materialisation', function (): void {
    Source::factory()->for($this->organisation)->create();
    Queue::fake();
    Process::fake();
    Http::fake();

    $reply = nativeRoutingCall($this->plain, ['target' => 'native'])
        ->assertJsonPath('result.structuredContent.source_id', $this->native->id)
        ->assertJsonPath('result.structuredContent.area', 'inbox')
        ->assertJsonPath('result.structuredContent.status', 'open');
    $proposal = Proposal::query()->sole();
    expect(Str::isUuid($proposal->stable_key))->toBeTrue();
    $reply->assertJsonPath('result.structuredContent.review_url', route('review.proposals.show', $proposal));
    $this->assertDatabaseEmpty('items');

    $this->patchJson('/api/v1/proposals/'.$proposal->id, ['status' => 'rejected'], ['Authorization' => 'Bearer '.$this->plain])
        ->assertUnprocessable()->assertJsonPath('error', 'forbidden');
    $this->actingAs($this->owner)->get(route('review.proposals.show', $proposal))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->where('canDecide', false));
    $this->actingAs($this->owner)->patch(route('review.proposals.update', $proposal), ['status' => 'accepted'])
        ->assertSessionHasErrors();
    expect($proposal->refresh()->status)->toBe(ProposalStatusEnum::Open);
    Queue::assertNotPushed(MaterialiseProposalJob::class);

    $proposal->forceFill(['status' => ProposalStatusEnum::Accepted, 'materialisation_status' => ProposalMaterialisationStatusEnum::Pending])->save();
    (new MaterialiseProposalJob($proposal->id))->handle(app(MaterialiseProposalAction::class));
    Process::assertNothingRan();
    Http::assertNothingSent();
});

it('uses the single writable repository or falls back to native in the exact scope', function (): void {
    $readOnly = GitCredential::factory()->for($this->organisation)->create(['host' => 'github.com', 'is_read_only' => true]);
    $git = Source::factory()->github()->for($this->organisation)->create(['git_credential_id' => $readOnly->id]);
    $company = Company::factory()->for($this->organisation)->create();
    Source::factory()->for($this->organisation)->for($company)->create(['scope_type' => ScopeTypeEnum::Company]);

    nativeRoutingCall($this->plain)->assertJsonPath('result.structuredContent.source_id', $this->native->id);
    $readOnly->update(['is_read_only' => false]);
    nativeRoutingCall($this->plain, ['stable_key' => 'notes/meeting'])
        ->assertJsonPath('result.structuredContent.source_id', $git->id);

    $other = Source::factory()->for($this->organisation)->create();
    nativeRoutingCall($this->plain, ['stable_key' => 'notes/meeting'])
        ->assertJsonPath('result.content.0.text', '[invalid_change] More than one writable source is available. Pass source_id.');
    nativeRoutingCall($this->plain, ['stable_key' => 'notes/meeting', 'source_id' => $other->id])
        ->assertJsonPath('result.structuredContent.source_id', $other->id);
});

it('does not disclose foreign or restricted proposal destinations', function (): void {
    $foreign = Source::factory()->create();
    $restricted = Source::factory()->for($this->organisation)->create(['default_visibility' => VisibilityEnum::Restricted]);

    foreach ([$foreign->id, $restricted->id, Str::uuid7()->toString()] as $sourceId) {
        nativeRoutingCall($this->plain, ['source_id' => $sourceId, 'stable_key' => 'notes/meeting'])
            ->assertJsonPath('result.content.0.text', '[out_of_perimeter] No writable source is available for this destination.');
    }

    $this->assertDatabaseEmpty('proposals');
});

it('keeps proposals bound when a repository is removed and prevents legacy retargeting', function (): void {
    Process::fake();
    $source = Source::factory()->for($this->organisation)->create();
    nativeRoutingCall($this->plain, ['stable_key' => 'notes/meeting'])
        ->assertJsonPath('result.structuredContent.source_id', $source->id);
    $proposal = Proposal::query()->sole();
    app(RemoveSourceAction::class)->execute($source);
    Source::factory()->for($this->organisation)->create();
    expect($proposal->refresh()->status)->toBe(ProposalStatusEnum::Rejected);

    $legacy = Proposal::factory()->create(['organisation_id' => $this->organisation->id, 'scope_id' => $this->organisation->id]);
    $this->actingAs($this->owner)->patch(route('review.proposals.update', $legacy), ['status' => 'accepted'])
        ->assertSessionHasErrors(['status' => 'Reopen this proposal with an explicit source_id before accepting it.']);
    expect($legacy->refresh()->status)->toBe(ProposalStatusEnum::Open);

    $legacy->update(['status' => ProposalStatusEnum::Accepted]);
    (new MaterialiseProposalJob($legacy->id))->handle(app(MaterialiseProposalAction::class));
    expect($legacy->refresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Failed)
        ->and($legacy->source_id)->toBeNull();
    Process::assertNothingRan();
});

it('blocks sensitive or invalid native drafts before persisting them', function (array $invalid): void {
    nativeRoutingCall($this->plain, ['target' => 'native', ...$invalid])->assertJsonPath('result.isError', true);
    $this->assertDatabaseEmpty('proposals');
})->with([
    'secret in title' => [['title' => '-----BEGIN PRIVATE KEY-----']],
    'personal data in body' => [['body' => 'Contact test-person@fixture-company.com']],
    'traversal' => [['path' => 'notes/../private.md']],
    'non-portable path' => [['path' => 'notes/con.md']],
]);

it('binds a native update to the item source and revision even when a repository shares its stable key', function (): void {
    $repository = Source::factory()->for($this->organisation)->create();
    $item = Item::factory()->for($this->organisation)->for($this->native)->create(['path' => 'notes/meeting.md']);
    Item::factory()->for($this->organisation)->for($repository)->create(['stable_key' => $item->stable_key]);
    $revision = ItemRevision::query()->create([
        'organisation_id' => $this->organisation->id,
        'source_id' => $this->native->id,
        'item_id' => $item->id,
        'stable_key' => $item->stable_key,
        'path' => $item->path,
        'area' => $item->area,
        'visibility' => $item->visibility->value,
        'type' => $item->type,
        'revision_hash' => hash('sha256', 'revision'),
        'metadata' => [],
        'created_at' => now(),
    ]);

    $change = [
        'action' => 'update',
        'source_id' => $this->native->id,
        'stable_key' => $item->stable_key,
        'base_content_hash' => $item->content_hash,
    ];
    nativeRoutingCall($this->plain, $change)
        ->assertJsonPath('result.content.0.text', '[base_required] Pass base_revision_id for a native item.');
    nativeRoutingCall($this->plain, [...$change, 'base_revision_id' => Str::uuid7()->toString()])
        ->assertJsonPath('result.content.0.text', '[stale_base] The native item revision changed. Re-read the item before proposing.');
    nativeRoutingCall($this->plain, [...$change, 'base_revision_id' => $revision->id])
        ->assertJsonPath('result.structuredContent.source_id', $this->native->id);

    expect(Proposal::query()->sole()->base_revision_id)->toBe($revision->id);
});
