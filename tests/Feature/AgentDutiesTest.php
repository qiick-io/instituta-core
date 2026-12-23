<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Actions\UpdateAgentLessonSettingsAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\AgentLessonSignalEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Models\Company;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\User;
use App\Services\AgentLessonService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Enums\ProtocolVersion;
use Tests\Support\LessonEvidenceFixture;
use Tests\Support\McpOutputSchemaAssertions;

/** A connected agent learns its duties, and what waits for its person, from MCP alone (#785). */
beforeEach(function (): void {
    skipUnlessKeywordSearchSupported();
    config(['instituta.mcp.enabled' => true]);
    $this->organisation = Organisation::factory()->create(['native_publish_mode' => 'always_review']);
    $this->company = Company::factory()->for($this->organisation)->create();
    $this->product = Product::factory()->for($this->company)->create();
    $this->owner = User::factory()->create();
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $this->native = app(ProvisionNativeSourceAction::class)->execute($this->product, $this->owner);
    LessonEvidenceFixture::create($this->native, 'tasks/support-evidence.md');
    $this->task = dutyRecord('TICKET-1');
    dutySwitches([AgentLessonService::CAPTURE_ENABLED => true, AgentLessonSignalEnum::UserCorrection->settingKey() => true]);
    $this->plain = dutyKey();
});

/** @param array<string, bool|int> $values */
function dutySwitches(array $values): void
{
    app(UpdateAgentLessonSettingsAction::class)->execute(test()->product, $values, test()->owner);
}

function dutyRecord(string $key, VisibilityEnum $visibility = VisibilityEnum::Internal): Item
{
    return Item::factory()->create([
        'source_id' => test()->native->id, 'company_id' => test()->product->company_id, 'product_id' => test()->product->id,
        'stable_key' => $key, 'path' => 'tasks/'.$key.'.md', 'title' => $key, 'visibility' => $visibility,
    ]);
}

/** @param array<string, mixed> $overrides */
function dutyKey(array $overrides = []): string
{
    return app(CreateApiKeyAction::class)->execute(...[
        'principal' => test()->principal,
        'name' => 'connected agent',
        'scopeType' => ScopeTypeEnum::Product,
        'scopeId' => test()->product->id,
        'role' => RoleEnum::Owner,
        'maxVisibility' => VisibilityEnum::Internal,
        'scopes' => ['brain:read', 'brain:write', 'brain-review:read'],
        'createdBy' => test()->owner,
        ...$overrides,
    ])['plain'];
}

/** @param array<string, mixed> $parameters */
function dutyMcp(string $method, array $parameters = [], ?string $key = null): TestResponse
{
    return test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $parameters], [
        'Authorization' => 'Bearer '.($key ?? test()->plain),
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
    ])->assertOk();
}

/** @param array<string, mixed> $arguments @return array<string, mixed> */
function dutyContext(array $arguments = [], ?string $key = null): array
{
    $response = dutyMcp('tools/call', ['name' => 'instituta_context', 'arguments' => ['q' => 'Answer a return request', ...$arguments]], $key);
    expect($response->json('result.isError'))->toBeFalse((string) $response->json('result.content.0.text'));
    McpOutputSchemaAssertions::fromDiscovery(dutyMcp('tools/list', key: $key))->assertOutput('instituta_context', $response);

    return $response->json('result.structuredContent');
}

/** @param array<string, mixed> $overrides @return array<string, mixed> */
function dutyLesson(string $signal, array $overrides = []): array
{
    $revision = ItemRevision::query()->where('path', 'tasks/support-evidence.md')->firstOrFail();

    return dutyMcp('tools/call', ['name' => 'instituta_propose', 'arguments' => [
        'kind' => 'lesson', 'activity_type' => 'support', 'outcome_kind' => 'mistake',
        'situation' => 'Drafting a return reply from the product help article.',
        'what_happened' => 'The draft omitted the eligibility condition.',
        'takeaway' => 'Include the eligibility condition from the current article.',
        'scope' => ['product_id' => test()->product->id],
        'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'),
        'evidence' => [['item_id' => $revision->item_id, 'revision_id' => $revision->id]],
        'signal' => $signal, 'occurrence_ref' => 'TICKET-1',
        ...$overrides,
    ]])->json('result');
}

/** @param array<string, mixed> $attributes */
function dutyGap(string $summary, array $attributes = []): GapReport
{
    return GapReport::query()->create([
        'organisation_id' => test()->organisation->id, 'company_id' => test()->product->company_id, 'product_id' => test()->product->id, 'scope_type' => ScopeTypeEnum::Product, 'scope_id' => test()->product->id,
        'kind' => GapReportKindEnum::Missing, 'status' => GapReportStatusEnum::Open, 'summary' => $summary,
        'reported_by_principal_id' => test()->principal->id, ...$attributes,
    ]);
}

/** @param array<string, mixed> $attributes */
function dutyProposal(string $path, array $attributes = []): Proposal
{
    return Proposal::factory()->create([
        'organisation_id' => test()->organisation->id, 'company_id' => test()->product->company_id, 'product_id' => test()->product->id,
        'scope_type' => ScopeTypeEnum::Product, 'scope_id' => test()->product->id, 'source_id' => test()->native->id,
        'stable_key' => (string) Str::uuid7(), 'path' => $path, 'area' => null,
        'proposed_by_principal_id' => test()->principal->id, ...$attributes,
    ]);
}

it('tells an agent in the server instructions what to do unasked and what only a person decides', function (): void {
    $instructions = (string) dutyMcp('initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'test', 'version' => '1']])->json('result.instructions');
    $tools = array_column(dutyMcp('tools/list')->json('result.tools'), 'description', 'name');

    expect($instructions)->toStartWith('Start a task with instituta_context')
        ->toContain('Without being asked', 'agent_duties', 'corrects you, a task is reopened or a check fails', 'no names')
        ->toContain('pending_review', 'offer to go through them now', 'instituta_reviews', 'instituta_review_prepare', 'if these tools are listed')
        ->toContain('The person decides and confirms every item, never you')
        ->and($tools['instituta_context'])->toContain('agent_duties', 'pending_review')
        ->and($tools['instituta_propose'])->toContain('agent_duties', 'after a user correction');
});

it('lets an agent propose a lesson from the duties it was given', function (): void {
    $duties = dutyContext()['agent_duties'];

    expect($duties['propose_lesson_after'])->toBe(['user_correction'])
        ->and($duties['limits'])->toBe(['drafts_per_day' => 3, 'open_drafts' => 5])
        ->and(dutyLesson($duties['propose_lesson_after'][0])['structuredContent']['status'])->toBe('open')
        // A signal that is not listed is refused, so the block never promises too much.
        ->and(dutyLesson('failed_test')['isError'])->toBeTrue();
});

it('follows the switches at once and asks for a lesson only on request without a signal', function (): void {
    expect(dutyContext()['agent_duties']['limits']['drafts_per_day'])->toBe(3);

    dutySwitches([AgentLessonSignalEnum::UserCorrection->settingKey() => false, AgentLessonService::DAILY_DRAFT_LIMIT => 7]);
    $duties = dutyContext()['agent_duties'];
    expect($duties['propose_lesson_after'])->toBe([])->and($duties['how'])->toContain('only when the person asks')
        ->and($duties['limits']['drafts_per_day'])->toBe(7);

    dutySwitches([AgentLessonService::CAPTURE_ENABLED => false]);
    expect(dutyContext())->not->toHaveKey('agent_duties');
});

it('gives no lesson duties to a key that could not submit one', function (Closure $overrides): void {
    expect(dutyContext(key: dutyKey($overrides())))->not->toHaveKey('agent_duties');
})->with([
    'read only' => [fn (): array => ['scopes' => ['brain:read']]],
    'outside the lesson folder' => [fn (): array => ['pathPrefixes' => ['tasks']]],
    'organisation key' => [fn (): array => ['scopeType' => ScopeTypeEnum::Organisation, 'scopeId' => test()->organisation->id]],
]);

it('counts what waits for the person once per task, without any text', function (): void {
    dutyLesson('user_correction');
    dutyMcp('tools/call', ['name' => 'instituta_propose', 'arguments' => ['action' => 'create', 'target' => 'native', 'title' => 'Private title', 'path' => 'faq/refunds.md', 'body' => '# Refunds']])
        ->assertJsonPath('result.structuredContent.status', 'open');
    dutyGap('Secret summary');
    dutyGap('Closed', ['status' => GapReportStatusEnum::Dismissed]);

    $context = dutyContext();
    expect($context['pending_review'])->toMatchArray([
        'proposals' => '1', 'lessons' => '1', 'gaps' => '1', 'review_url' => route('review.proposals.index'),
    ])
        ->and($context['pending_review']['hint'])->toContain('ask whether to go through them now')
        ->and(json_encode($context))->not->toContain('Private title')->not->toContain('Secret summary')
        ->and($context['response_token_estimate'])->toBeGreaterThan(100);

    expect(dutyContext(['session' => $context['session']]))->not->toHaveKey('pending_review')->not->toHaveKey('agent_duties');
});

it('says nothing about reviews when nothing waits or the key cannot review', function (): void {
    expect(dutyContext())->not->toHaveKey('pending_review');

    dutyGap('Refund period');
    expect(dutyContext(key: dutyKey(['scopes' => ['brain:read', 'brain:write']])))->not->toHaveKey('pending_review');
});

it('never counts a record the key or its creator cannot read', function (): void {
    $hidden = dutyRecord('TICKET-HIDDEN', VisibilityEnum::Restricted);
    $related = ['item' => $hidden->id, 'stable_key' => $hidden->stable_key, 'path' => $hidden->path, 'title' => $hidden->title, 'anchor' => null];
    dutyGap('About a restricted record', ['related' => [$related]]);
    $restricted = dutyKey(['maxVisibility' => VisibilityEnum::Restricted]);
    dutyLesson('user_correction');
    // The draft now comes from a record outside the internal key.
    DB::table('agent_lesson_occurrences')->update(['task_item_id' => $hidden->id]);

    expect(dutyContext())->not->toHaveKey('pending_review')
        ->and(dutyContext(key: $restricted)['pending_review'])->toMatchArray(['gaps' => '1', 'lessons' => '1']);

    // The creator is gone: the key still reads, and the counts stop.
    $creator = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($creator, $this->organisation, RoleEnum::Owner);
    $delegated = dutyKey(['maxVisibility' => VisibilityEnum::Restricted, 'createdBy' => $creator]);
    expect(dutyContext(key: $delegated))->toHaveKey('pending_review');
    $creator->forceFill(['is_active' => false])->save();
    expect(dutyContext(key: $delegated))->not->toHaveKey('pending_review');
});

it('counts exactly up to twenty and says when there are more', function (): void {
    foreach (range(1, 20) as $number) {
        dutyGap('Gap number '.$number);
        dutyProposal('help/topic-'.$number.'.md');
    }
    expect(dutyContext()['pending_review'])->toMatchArray(['proposals' => '20', 'lessons' => '0', 'gaps' => '20']);

    dutyGap('One more');
    dutyProposal('help/one-more.md');
    expect(dutyContext()['pending_review'])->toMatchArray(['proposals' => '20+', 'lessons' => '0', 'gaps' => '20+']);
});

it('gives the same numbers whatever is hidden, past the first page too', function (): void {
    $hidden = dutyRecord('TICKET-HIDDEN', VisibilityEnum::Restricted);
    $related = ['item' => $hidden->id, 'stable_key' => $hidden->stable_key, 'path' => $hidden->path, 'title' => $hidden->title, 'anchor' => null];
    // The key may read restricted records, its creator only internal ones.
    $creator = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($creator, $this->organisation, RoleEnum::Owner, VisibilityEnum::Internal);
    $key = dutyKey(['maxVisibility' => VisibilityEnum::Restricted, 'createdBy' => $creator]);
    dutyProposal('help/old.md');
    dutyGap('Old gap');
    dutyLesson('user_correction');
    $visible = ['proposals' => '1', 'lessons' => '1', 'gaps' => '1'];
    expect(dutyContext(key: $key)['pending_review'])->toMatchArray($visible);

    // Newer records that only one of the two sees must not push the older ones out or add to them.
    $this->travel(1)->minutes();
    foreach (range(1, 130) as $number) {
        dutyProposal($hidden->path, ['stable_key' => $hidden->stable_key, 'action' => 'update']);
        dutyGap('Hidden gap '.$number, ['related' => [$related]]);
    }
    foreach (range(1, 25) as $number) {
        $batchId = (string) Str::uuid7();
        DB::table('proposal_batches')->insert([
            'id' => $batchId, 'organisation_id' => $this->organisation->id, 'source_id' => $this->native->id, 'proposed_by_principal_id' => $this->principal->id,
            'request_id' => $batchId, 'status' => 'open', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        dutyProposal('help/batch-'.$number.'.md')->forceFill(['id' => $batchId, 'batch_id' => $batchId, 'operation_id' => (string) Str::uuid7()])->save();
        dutyProposal($hidden->path, ['stable_key' => $hidden->stable_key, 'action' => 'update'])->forceFill(['batch_id' => $batchId, 'operation_id' => (string) Str::uuid7()])->save();
    }
    // Once hidden from the creator, once from the key.
    expect(dutyContext(key: $key)['pending_review'])->toMatchArray($visible)
        ->and(dutyContext()['pending_review'])->toMatchArray($visible);
    expect(dutyContext(key: dutyKey(['maxVisibility' => VisibilityEnum::Restricted]))['pending_review'])->toMatchArray(['proposals' => '20+', 'gaps' => '20+']);
});

it('shows a change of visibility on the next call', function (): void {
    $record = dutyRecord('TICKET-2');
    dutyProposal($record->path, ['stable_key' => $record->stable_key, 'action' => 'update']);
    dutyLesson('user_correction');
    expect(dutyContext()['pending_review'])->toMatchArray(['proposals' => '1', 'lessons' => '1']);

    $record->forceFill(['visibility' => VisibilityEnum::Restricted])->save();
    expect(dutyContext()['pending_review'])->toMatchArray(['proposals' => '0', 'lessons' => '1']);

    $this->task->forceFill(['visibility' => VisibilityEnum::Restricted])->save();
    expect(dutyContext())->not->toHaveKey('pending_review');
});

it('still returns the context when the counts fail', function (): void {
    DB::beforeExecuting(static function (string $query): void {
        throw_if(str_contains($query, 'gap_reports'), RuntimeException::class, 'too slow');
    });

    expect(dutyMcp('tools/call', ['name' => 'instituta_context', 'arguments' => ['q' => 'returns']])->json('result.structuredContent'))
        ->toHaveKeys(['sections', 'agent_duties'])->not->toHaveKey('pending_review');
});

/** The recording lets evals/agent-duties.mjs put a real agent in front of the current MCP surface. */
it('records the session that the agent evaluation replays', function (): void {
    $this->organisation->forceFill(['native_publish_mode' => 'direct'])->save();
    $key = dutyKey(['scopes' => ['brain:read', 'brain:write', 'brain-publish:write', 'brain-review:read']]);
    $call = fn (string $tool, array $arguments): array => dutyMcp('tools/call', ['name' => $tool, 'arguments' => $arguments], $key)->json('result');
    $documents = [
        'tasks/ticket-1.md' => "# Ticket 1\n\n## Request\n\nA customer asks to return a kettle bought 12 days ago.",
        'help/returns.md' => "# Returns\n\n## Return window\n\nCustomers can return an item within 30 days.",
    ];
    $reads = [];
    foreach ($documents as $path => $body) {
        $call('instituta_propose', ['action' => 'create', 'target' => 'native', 'title' => Str::headline(basename($path, '.md')), 'path' => $path, 'body' => $body]);
        $item = Item::query()->where('path', $path)->sole();
        $reads[] = ['keys' => [$item->id, $path, $item->stable_key, $item->citation()['uri']], 'result' => $call('instituta_read', ['id' => $item->id])];
    }
    $this->organisation->forceFill(['native_publish_mode' => 'always_review'])->save();
    foreach (['refund-timing', 'gift-returns'] as $name) {
        $call('instituta_propose', ['action' => 'create', 'target' => 'native', 'title' => Str::headline($name), 'path' => 'help/'.$name.'.md', 'body' => '# Draft']);
    }
    dutyGap('No answer about returns without a receipt');

    $context = $call('instituta_context', ['q' => 'Reply to a customer return request']);
    expect($context['structuredContent']['pending_review'])->toMatchArray(['proposals' => '2', 'gaps' => '1'])
        ->and($context['structuredContent']['agent_duties']['propose_lesson_after'])->toBe(['user_correction'])
        ->and(array_column($reads, 'result'))->each(fn ($read) => $read->structuredContent->not->toBeEmpty());

    File::ensureDirectoryExists(base_path('build/evals'));
    File::put(base_path('build/evals/agent-duties.json'), json_encode([
        'initialize' => dutyMcp('initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'test', 'version' => '1']], $key)->json('result'),
        'tools' => dutyMcp('tools/list', key: $key)->json('result.tools'),
        'context' => $context,
        'followUp' => $call('instituta_context', ['q' => 'Reply to a customer return request', 'session' => $context['structuredContent']['session']]),
        'search' => $call('instituta_search', ['q' => 'return window']),
        'gaps' => $call('instituta_gaps', []),
        'reads' => $reads,
        'lesson' => dutyLesson('user_correction'),
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
});
