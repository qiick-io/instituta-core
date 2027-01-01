<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\PruneVaultHistoryAction;
use App\Actions\PublishVaultSnapshotAction;
use App\Actions\RecordAgentLessonDeliveryAction;
use App\Actions\RollUpBrainUsageAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\BrainCallUsageData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\BrainClientTypeEnum;
use App\Enums\BrainResultKindEnum;
use App\Enums\OffboardingStatusEnum;
use App\Models\AgentLesson;
use App\Models\AgentSession;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\ContextFreeze;
use App\Models\ContractCall;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\OffboardingRequest;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Models\VaultVersion;
use App\Services\BrainRequestScopeService;
use App\Services\ContractAuditService;
use App\Services\IndexedContractService;
use App\Services\Mcp\McpReadResponseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Mcp\Enums\MetaKey;

beforeEach(function (): void {
    config(['instituta.mcp.enabled' => true]);
    $this->travelTo('2026-12-22 10:00:00');
    $this->organisation = Organisation::factory()->create();
    $this->company = Company::factory()->for($this->organisation)->create();
    $this->product = Product::factory()->for($this->company)->create();
});

/** @param array<string, mixed> $attributes */
function usageCall(array $attributes = []): ContractCall
{
    $organisation = test()->organisation;

    return ContractCall::factory()->create([
        'principal_id' => null, 'organisation_id' => $organisation->id, 'scope_id' => $organisation->id,
        'tool_or_endpoint' => 'instituta_context', 'client_type' => 'claude', 'sections' => [],
        ...$attributes,
    ]);
}

function usageItem(): Item
{
    return Item::factory()->for(Source::factory()->create(['organisation_id' => test()->organisation->id]))
        ->create(['organisation_id' => test()->organisation->id]);
}

function usageLesson(Item $item): AgentLesson
{
    $lesson = new AgentLesson;
    $lesson->forceFill([
        'id' => (string) Str::uuid(),
        'organisation_id' => test()->organisation->id, 'product_id' => test()->product->id, 'source_id' => $item->source_id,
        'proposal_id' => Proposal::factory()->create(['organisation_id' => test()->organisation->id])->id, 'item_id' => $item->id,
        'activity_type' => 'support', 'outcome_kind' => 'mistake', 'situation' => 's', 'what_happened' => 'w', 'takeaway' => 't',
        'scope' => ['product_id' => test()->product->id], 'expires_at' => now()->addDay(),
    ])->save();

    return $lesson;
}

function rollUpUsage(): int
{
    return app(RollUpBrainUsageAction::class)->execute();
}

/** @return list<array<string, mixed>> */
function usageRows(string $table): array
{
    return DB::table($table)->orderBy('day')->get()->map(fn (object $row): array => (array) $row)->all();
}

it('ranks per-item reads and omissions without exposing items outside the connection', function (): void {
    $scope = ['organisation_id' => $this->organisation->id, 'company_id' => $this->company->id, 'product_id' => $this->product->id];
    $source = Source::factory()->create([...$scope, 'scope_type' => ScopeTypeEnum::Product]);
    $item = fn (string $title, VisibilityEnum $visibility = VisibilityEnum::Internal): Item => Item::factory()->for($source)->create([
        ...$scope, 'title' => $title, 'visibility' => $visibility, 'created_at' => now()->subDays(20),
    ]);
    $read = $item('Opened guidance');
    $readBefore = $item('Earlier guidance');
    $omitted = $item('Deferred guidance');
    $hidden = $item('Hidden guidance', VisibilityEnum::Restricted);
    foreach ([now()->subDays(10), now()] as $when) {
        usageCall(['tool_or_endpoint' => 'instituta_get', 'sections' => [$read->id => [''], $hidden->id => ['']], 'called_at' => $when]);
    }
    usageCall(['tool_or_endpoint' => 'instituta_get', 'sections' => [$readBefore->id => ['']], 'called_at' => now()->subDays(10)]);
    usageCall(['omitted_item_ids' => [$omitted->id, $hidden->id], 'called_at' => now()]);
    expect(rollUpUsage())->toBe(4)->and(rollUpUsage())->toBe(0);

    $principal = app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(), $this->organisation, RoleEnum::Owner);
    $key = app(CreateApiKeyAction::class)->execute(
        principal: $principal, name: 'Usage fixture', scopeType: ScopeTypeEnum::Product, scopeId: $this->product->id,
        role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Internal, scopes: [ApiKeyScopeEnum::BrainRead->value],
    )['plain'];
    $response = fn (int $days) => $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
        'name' => 'instituta_stats', 'arguments' => ['view' => 'items', 'period_days' => $days, 'product_id' => $this->product->id],
    ]], ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$key])->assertOk()->assertJsonPath('result.isError', false);

    $response(7)->assertJsonPath('result.structuredContent.most_read', [['id' => $read->id, 'title' => $read->title, 'count' => 1]])
        ->assertJsonPath('result.structuredContent.most_omitted', [['id' => $omitted->id, 'title' => $omitted->title, 'count' => 1]])
        ->assertJsonPath('result.structuredContent.never_read', [['id' => $omitted->id, 'title' => $omitted->title]])
        ->assertJsonPath('result.structuredContent.first_omission_on', '2026-12-22')
        ->assertDontSee($hidden->id)->assertDontSee($principal->id);
    $response(14)->assertJsonPath('result.structuredContent.never_read', null);
});

it('records what context, search and read returned without storing any text', function (): void {
    $item = usageItem();
    $item->forceFill(['title' => 'Refund handling', 'visibility' => VisibilityEnum::Internal, 'trust_level' => 'authoritative'])->save();
    $section = ItemSection::factory()->for($item)->create([
        'anchor' => 'refund-window', 'heading' => 'Refund window', 'body' => 'Refund requests close after thirty days.',
        'markdown' => 'Refund requests close after thirty days.',
    ]);
    $vault = VaultVersion::factory()->for($this->organisation)->create(['sequence' => 1]);
    app(PublishVaultSnapshotAction::class)->writeRevisions($vault, [$item->id]);
    $owner = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $this->organisation, RoleEnum::Owner);
    $key = app(CreateApiKeyAction::class)->execute(
        principal: $principal, name: 'Agent', scopeType: ScopeTypeEnum::Organisation, scopeId: $this->organisation->id,
        role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Internal, scopes: [ApiKeyScopeEnum::BrainRead->value],
    )['plain'];
    $call = fn (string $tool, array $arguments) => $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => $arguments, '_meta' => [MetaKey::CLIENT_INFO->value => ['name' => 'Claude Code of Jane Roe', 'version' => '2']]],
    ], ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$key])
        ->assertOk()->assertJsonPath('result.isError', false);

    $question = 'refund requests window zebrafish';
    $start = $call('instituta_context', ['q' => $question, 'product_id' => $this->product->id]);
    $session = $start->json('result.structuredContent.session');
    $responses = [
        $start,
        $call('instituta_context', ['q' => $question, 'session' => $session]),
        $call('instituta_search', ['q' => $question, 'session' => $session]),
        $call('instituta_read', ['id' => $item->id, 'anchor' => $section->anchor, 'session' => $session]),
        $call('instituta_read', ['id' => $item->id]),
        $call('instituta_read', ['sections' => [['item' => $item->id, 'anchor' => 'caller-text'], ['item' => $item->id, 'anchor' => $section->anchor]]]),
        $call('instituta_read', ['id' => $item->id, 'anchor' => 'caller-text']),
        $call('instituta_changes', ['since' => '2026-12-20T00:00:00Z']),
    ];

    $served = [$item->id => [BrainCallUsageData::sectionKey($item->id, 'refund-window')]];
    $rows = ContractCall::query()->orderBy('id')->get();
    expect($rows)->toHaveCount(8)
        ->and($rows->pluck('client_type')->unique()->values()->all())->toBe([BrainClientTypeEnum::Claude, null])
        ->and($rows->pluck('agent_session_id')->all())->toBe([$session, $session, $session, $session, null, null, null, null])
        ->and($rows->pluck('is_task_start')->all())->toBe([true, false, false, false, false, false, false, false])
        ->and($rows->pluck('sections')->all())->toBe([$served, $served, $served, $served, [$item->id => ['']], $served, null, null])
        ->and($rows[0]->target_product_id)->toBe($this->product->id)
        ->and($rows[0]->result_kind)->toBeIn([BrainResultKindEnum::Governing, BrainResultKindEnum::Evidence])
        ->and($rows[0]->top_visibility)->toBe(VisibilityEnum::Internal)
        ->and($rows[2]->result_kind)->toBeNull();

    foreach ($responses as $index => $response) {
        $estimate = $response->json('result.structuredContent.response_token_estimate');
        expect($estimate)->toBeInt()->toBeGreaterThan(0)
            ->and((int) $rows[$index]->getAttribute('response_token_estimate'))->toBe($estimate)
            ->and($rows[$index]->getAttribute('response_omitted_count'))->toBe($response->json('result.structuredContent.omitted_count'));
    }

    $stored = json_encode($rows->map->getAttributes());
    foreach (['zebrafish', 'Jane', 'thirty days', 'Refund', 'refund-window', 'caller-text'] as $text) {
        expect($stored)->not->toContain($text);
    }
});

it('retains per-tool response percentiles, repeated references and release markers in daily history', function (): void {
    $session = AgentSession::factory()->create();
    $item = usageItem();
    $scope = ['target_product_id' => $this->product->id, 'response_visibility' => 'internal'];
    $record = fn (array $attributes) => usageCall([...$scope, ...$attributes]);
    $record([
        'called_at' => now()->subDay(), 'tool_or_endpoint' => 'instituta_context',
        'response_release' => '1.0.0', 'response_token_estimate' => 80,
        'agent_session_id' => $session->id, 'response_has_session' => true, 'item_ids' => [$item->id],
        // An older worker can mark ordinary usage before a current worker counts the response.
        'rolled_up_at' => now(),
    ]);
    expect(rollUpUsage())->toBe(1);

    $repeated = $record([
        'tool_or_endpoint' => 'instituta_get_section', 'response_release' => '1.0.1',
        'response_token_estimate' => 20, 'response_omitted_count' => 1,
        'agent_session_id' => $session->id, 'response_has_session' => true, 'item_ids' => [$item->id],
    ]);
    $record([
        'tool_or_endpoint' => 'instituta_get', 'response_release' => '1.0.1',
        'response_token_estimate' => 70, 'response_omitted_count' => 0, 'response_has_session' => false, 'item_ids' => [$item->id],
    ]);
    $record(['tool_or_endpoint' => 'instituta_get', 'token_estimate' => 1000]);
    $record([
        'tool_or_endpoint' => 'instituta_get', 'response_release' => 'private',
        'response_token_estimate' => 900, 'response_has_session' => false, 'response_visibility' => 'restricted',
    ]);
    expect(rollUpUsage())->toBe(4)->and(rollUpUsage())->toBe(0);
    expect((int) $repeated->fresh()->getAttribute('response_repeated_items'))->toBe(1);
    $session->delete();

    $principal = app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(), $this->organisation, RoleEnum::Owner);
    $key = app(CreateApiKeyAction::class)->execute(
        principal: $principal, name: 'Usage fixture', scopeType: ScopeTypeEnum::Product, scopeId: $this->product->id,
        role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Internal, scopes: [ApiKeyScopeEnum::BrainRead->value],
    )['plain'];
    $stats = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
        'name' => 'instituta_stats', 'arguments' => ['view' => 'usage', 'period_days' => 7, 'product_id' => $this->product->id],
    ]], ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$key])
        ->assertOk()->assertJsonPath('result.isError', false);

    $stats->assertJsonPath('result.structuredContent.agent_responses.days.1', [
        'day' => '2026-12-22', 'tool' => 'instituta_read', 'calls' => 2,
        'p50_estimated_tokens' => 24, 'p95_estimated_tokens' => 96, 'repeated_share' => 100, 'omitted_share' => 33.3,
    ])->assertJsonPath('result.structuredContent.agent_responses.release_markers', [
        ['day' => '2026-12-21', 'release' => '1.0.0'], ['day' => '2026-12-22', 'release' => '1.0.1'],
    ]);
});

it('bounds histogram bins independently of exact estimates and release markers', function (): void {
    foreach (range(1, 200) as $estimate) {
        usageCall([
            'response_token_estimate' => $estimate * 10000,
            'response_visibility' => 'internal',
            'response_has_session' => $estimate % 2 === 0,
            'response_release' => $estimate % 2 === 0 ? 'first' : 'second',
        ]);
    }

    expect(rollUpUsage())->toBe(200);
    $history = DB::table('brain_response_days');
    $bins = $history->clone()->whereNotNull('token_bin_upper');
    expect($bins->count())->toBeLessThanOrEqual(36)
        ->and((int) $bins->sum('calls'))->toBe(200)
        ->and((int) $bins->max('token_bin_upper'))->toBe(1048576)
        ->and($history->whereNull('token_bin_upper')->pluck('release_label')->sort()->values()->all())->toBe(['first', 'second']);
});

it('persists a queued MCP read audit once when the handler throws', function (bool $hasLessonTransaction): void {
    $perimeter = ownerPerimeterForUsage();
    $measurement = new McpReadResponseService;
    $failure = new RuntimeException('Failure after the read');

    expect(fn () => $measurement->measure(function () use ($perimeter, $measurement, $hasLessonTransaction, $failure): never {
        app(ContractAuditService::class)->recordRead('instituta_read', $perimeter);
        if ($hasLessonTransaction) {
            $measurement->beginLessonDelivery($this->organisation->id);
            Company::factory()->for($this->organisation)->create(['name' => 'Rolled back company']);
        }

        throw $failure;
    }))->toThrow($failure);

    $stored = ContractCall::query()->sole();
    expect($stored->tool_or_endpoint)->toBe('instituta_read')
        ->and($stored->getAttribute('response_token_estimate'))->toBeNull()
        ->and(Company::query()->where('name', 'Rolled back company')->exists())->toBeFalse()
        ->and(McpReadResponseService::active())->toBeNull();
})->with([false, true]);

it('leaves the read unaudited when its enclosing snapshot rolls back', function (): void {
    $perimeter = ownerPerimeterForUsage();
    $failure = new RuntimeException('Snapshot failed');
    expect(fn () => (new McpReadResponseService)->measure(fn () => DB::transaction(function () use ($perimeter, $failure): never {
        app(ContractAuditService::class)->recordRead('instituta_read', $perimeter);

        throw $failure;
    })))->toThrow($failure);

    $this->assertDatabaseEmpty('contract_calls');
});

it('marks a context call as empty and keeps relevance unmeasured when nothing matches', function (): void {
    $perimeter = ownerPerimeterForUsage();
    app(IndexedContractService::class)->context($perimeter, null, 'nothing matches this');

    $call = ContractCall::query()->sole();
    expect($call->result_kind)->toBe(BrainResultKindEnum::Empty)
        ->and($call->is_low_relevance)->toBeNull()
        ->and($call->top_visibility)->toBeNull()
        ->and($call->sections)->toBe([])
        ->and($call->client_type)->toBe(BrainClientTypeEnum::Assistant)
        // Without a published snapshot there is no session, and the task still counts.
        ->and($call->agent_session_id)->toBeNull()
        ->and($call->is_task_start)->toBeTrue();
});

function ownerPerimeterForUsage(): PerimeterData
{
    $principal = app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(), test()->organisation, RoleEnum::Owner);

    return app(BrainRequestScopeService::class)
        ->forScope($principal, ScopeTypeEnum::Organisation, test()->organisation->id);
}

it('maps the client to a fixed label from the OAuth client, the MCP client and the user agent, in that order', function (
    ?string $oauthClient, ?string $mcpClient, string $agent, string $path, BrainClientTypeEnum $expected,
): void {
    $key = new ApiKey(['name' => $oauthClient ?? 'Codex key of Jane Roe']);
    $key->oauth_client_id = $oauthClient === null ? null : (string) Str::uuid();
    $request = Request::create($path, 'POST', $mcpClient === null ? [] : [
        'params' => ['_meta' => [MetaKey::CLIENT_INFO->value => ['name' => $mcpClient]]],
    ], server: ['HTTP_USER_AGENT' => $agent]);

    expect(BrainClientTypeEnum::forCall($key, $request))->toBe($expected);
})->with([
    'OAuth client' => ['MCP OAuth: ChatGPT', 'cursor', 'claude-code/2', '/mcp', BrainClientTypeEnum::ChatGpt],
    'MCP client' => [null, 'Visual Studio Code', 'claude-code/2', '/mcp', BrainClientTypeEnum::Copilot],
    'unknown names fall through' => ['MCP OAuth: Jane', 'jane', 'codex_cli_rs/1', '/mcp', BrainClientTypeEnum::Codex],
    'REST' => [null, null, 'curl/8', '/api/v1/context', BrainClientTypeEnum::Api],
    'key names are not read' => [null, null, 'node', '/mcp', BrainClientTypeEnum::Other],
]);

it('keeps people, keys, sessions and free text out of the daily tables', function (): void {
    expect(Schema::getColumnListing('brain_call_days'))->toEqualCanonicalizing([
        'day', 'bucket', 'organisation_id', 'company_id', 'product_id', 'operation', 'client_type', 'activity_type', 'top_visibility',
        'calls', 'tasks', 'governing_calls', 'evidence_calls', 'empty_calls', 'relevance_measured_calls', 'low_relevance_calls',
    ])->and(Schema::getColumnListing('brain_item_days'))->toEqualCanonicalizing([
        'item_id', 'day', 'section_key', 'organisation_id', 'context_hits', 'search_hits', 'read_hits', 'lesson_deliveries', 'omitted_hits',
    ]);
});

it('summarises a day by operation, product, client and item', function (): void {
    $item = usageItem();
    $deleted = (string) Str::uuid();
    $shared = ['target_product_id' => $this->product->id, 'activity_type' => 'support', 'top_visibility' => 'internal'];
    usageCall([...$shared, 'result_kind' => 'governing', 'is_low_relevance' => false, 'is_task_start' => true, 'sections' => [$item->id => ['a', 'b', BrainCallUsageData::RESOLVED_SUMMARY], $deleted => ['x']]]);
    usageCall([...$shared, 'result_kind' => 'evidence', 'is_low_relevance' => true, 'sections' => [$item->id => ['a']]]);
    usageCall([...$shared, 'result_kind' => 'empty']);
    usageCall(['tool_or_endpoint' => 'instituta_search', 'client_type' => 'codex', 'sections' => [$item->id => ['a']]]);
    usageCall(['tool_or_endpoint' => 'instituta_get', 'sections' => [$item->id => ['']]]);
    usageCall(['tool_or_endpoint' => 'instituta_outline']);
    // Not counted: a read that found nothing and other tools.
    usageCall(['tool_or_endpoint' => 'instituta_get', 'sections' => null]);
    usageCall(['tool_or_endpoint' => 'instituta_health']);

    expect(rollUpUsage())->toBe(8)
        ->and(ContractCall::query()->whereNull('rolled_up_at')->exists())->toBeFalse();

    $calls = collect(usageRows('brain_call_days'))->keyBy('operation');
    expect($calls)->toHaveCount(3)
        ->and($calls['context'])->toMatchArray([
            'day' => '2026-12-22', 'organisation_id' => $this->organisation->id, 'company_id' => $this->company->id,
            'product_id' => $this->product->id, 'client_type' => 'claude', 'activity_type' => 'support', 'top_visibility' => 'internal',
            'calls' => 3, 'tasks' => 1, 'governing_calls' => 1, 'evidence_calls' => 1, 'empty_calls' => 1,
            'relevance_measured_calls' => 2, 'low_relevance_calls' => 1,
        ])
        ->and($calls['search'])->toMatchArray(['calls' => 1, 'client_type' => 'codex', 'product_id' => null, 'company_id' => null])
        ->and($calls['read'])->toMatchArray(['calls' => 2, 'tasks' => 0]);

    $items = collect(usageRows('brain_item_days'))->keyBy('section_key');
    expect($items->keys()->sort()->values()->all())->toBe(['', 'a', 'b'])
        ->and($items['a'])->toMatchArray(['item_id' => $item->id, 'context_hits' => 2, 'search_hits' => 1, 'read_hits' => 0, 'lesson_deliveries' => 0])
        ->and($items[''])->toMatchArray(['context_hits' => 0, 'read_hits' => 1]);
});

it('counts a lesson delivery once and keeps the count after its session is pruned', function (): void {
    $item = usageItem();
    $lesson = usageLesson($item);
    [$first, $second] = [AgentSession::factory()->create()->id, AgentSession::factory()->create()->id];

    $deliver = app(RecordAgentLessonDeliveryAction::class);
    expect([$deliver->execute($lesson, $first), $deliver->execute($lesson, $first), $deliver->execute($lesson, $second)])->toBe([true, false, true]);
    AgentSession::query()->delete();
    rollUpUsage();

    $this->assertDatabaseEmpty('agent_lesson_deliveries');
    expect(usageRows('brain_item_days'))->toHaveCount(1)
        ->and(usageRows('brain_item_days')[0])->toMatchArray(['day' => '2026-12-22', 'section_key' => '', 'context_hits' => 0, 'lesson_deliveries' => 2]);
});

it('counts a delivery on the day of its own timestamp when midnight passes meanwhile', function (): void {
    $lesson = usageLesson(usageItem());
    $session = AgentSession::factory()->create()->id;
    $this->travelTo('2026-12-22 23:59:59');
    DB::listen(function ($query): void {
        if (str_contains($query->sql, 'agent_lesson_deliveries')) {
            $this->travelTo('2026-12-23 00:00:00');
        }
    });

    expect(app(RecordAgentLessonDeliveryAction::class)->execute($lesson, $session))->toBeTrue()
        ->and(DB::table('agent_lesson_deliveries')->value('delivered_at'))->toBe('2026-12-22 23:59:59')
        ->and(usageRows('brain_item_days')[0]['day'])->toBe('2026-12-22');
});

it('does not recreate totals that are past their retention', function (): void {
    $item = usageItem();
    foreach (['2024-11-21 23:59:59', '2024-11-22 00:00:00'] as $calledAt) {
        usageCall(['called_at' => $calledAt, 'sections' => [$item->id => ['a']]]);
    }

    expect(rollUpUsage())->toBe(2)
        ->and(array_column(usageRows('brain_call_days'), 'day'))->toBe(['2024-11-22'])
        ->and(array_column(usageRows('brain_item_days'), 'day'))->toBe(['2024-11-22'])
        // Counted or skipped, the call can now be pruned.
        ->and(ContractCall::query()->whereNull('rolled_up_at')->exists())->toBeFalse();
});

it('counts a backlog in bounded batches', function (): void {
    $template = usageCall()->getAttributes();
    ContractCall::query()->delete();
    foreach (range(1, 3) as $batch) {
        ContractCall::query()->insert(array_map(static fn (int $call): array => [...$template, 'id' => (string) Str::uuid()], range(1, 400)));
    }

    DB::enableQueryLog();
    expect(rollUpUsage())->toBe(1200);
    $reads = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => str_contains($query, 'tool_or_endpoint'));

    expect(usageRows('brain_call_days'))->toHaveCount(1)
        ->and(usageRows('brain_call_days')[0]['calls'])->toBe(1200)
        ->and($reads)->toHaveCount(3);
});

it('counts every call once across repeated runs, missed days and late arrivals', function (): void {
    $item = usageItem();
    $calledAt = ['2026-11-01 12:00:00', '2026-12-20 12:00:00', '2026-12-22 08:00:00'];
    foreach ($calledAt as $moment) {
        usageCall(['called_at' => $moment, 'sections' => [$item->id => ['a']]]);
    }
    expect(rollUpUsage())->toBe(3)->and(rollUpUsage())->toBe(0);

    // A call for a day that was counted long ago still lands on that day.
    usageCall(['called_at' => '2026-12-20 23:59:59', 'sections' => [$item->id => ['a', 'b']]]);
    expect(rollUpUsage())->toBe(1)
        ->and(DB::table('brain_call_days')->orderBy('day')->pluck('calls', 'day')->all())->toBe(['2026-11-01' => 1, '2026-12-20' => 2, '2026-12-22' => 1])
        ->and(DB::table('brain_item_days')->where('section_key', 'a')->orderBy('day')->pluck('context_hits', 'day')->all())
        ->toBe(['2026-11-01' => 1, '2026-12-20' => 2, '2026-12-22' => 1]);
});

it('ignores a call that a running request records after its client was erased', function (): void {
    OffboardingRequest::factory()->create(['company_id' => $this->company->id, 'status' => OffboardingStatusEnum::Erased]);
    usageCall(['target_product_id' => $this->product->id]);
    usageCall(['company_id' => $this->company->id]);

    expect(rollUpUsage())->toBe(2);
    $this->assertDatabaseEmpty('brain_call_days');
});

it('continues the task while the session is reused and starts one when a freeze replaces it', function (): void {
    $frozen = VaultVersion::factory()->for($this->organisation)->create(['sequence' => 1]);
    VaultVersion::factory()->for($this->organisation)->create(['sequence' => 2]);
    $principal = app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(), $this->organisation, RoleEnum::Owner);
    $key = app(CreateApiKeyAction::class)->execute(
        principal: $principal, name: 'Agent', scopeType: ScopeTypeEnum::Organisation, scopeId: $this->organisation->id,
        role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Internal, scopes: [ApiKeyScopeEnum::BrainRead->value],
    )['plain'];
    $context = fn (array $arguments) => $this->withToken($key)->getJson('/api/v1/context?'.http_build_query(['scope' => $this->organisation->id, 'q' => 'refunds', ...$arguments]))->assertOk();

    $session = $context([])->json('session');
    expect($session)->toBeString();
    $context(['session' => $session])->assertJsonPath('session', $session);

    expect(ContractCall::query()->orderBy('id')->pluck('is_task_start')->all())->toBe([true, false])
        ->and(ContractCall::query()->pluck('agent_session_id')->unique()->all())->toBe([$session]);

    // A freeze serves another snapshot, so the call gets a fresh session and starts a new task.
    ContextFreeze::factory()->create([
        'organisation_id' => $this->organisation->id, 'vault_version_id' => $frozen->id, 'frozen_by_principal_id' => $principal->id,
    ]);
    $freshSession = $context(['session' => $session])->json('session');
    $context(['session' => $freshSession])->assertJsonPath('session', $freshSession);

    expect($freshSession)->toBeString()->not->toBe($session)
        ->and(ContractCall::query()->orderBy('id')->pluck('is_task_start')->all())->toBe([true, false, true, false]);
});

it('counts older calls without a client but leaves their items unmeasured', function (): void {
    $older = ['client_type' => null, 'sections' => null];
    usageCall([...$older, 'item_ids' => [usageItem()->id]]);
    usageCall([...$older, 'tool_or_endpoint' => 'instituta_get', 'item_ids' => []]);

    rollUpUsage();

    expect(usageRows('brain_call_days'))->toHaveCount(1)
        ->and(usageRows('brain_call_days')[0])->toMatchArray(['operation' => 'context', 'client_type' => null, 'calls' => 1, 'tasks' => 0])
        ->and(usageRows('brain_item_days'))->toBe([]);
});

it('leaves totals and calls untouched when a batch fails halfway, and counts them on the next run', function (): void {
    $item = usageItem();
    usageCall(['sections' => [$item->id => ['a']]]);
    rollUpUsage();
    $snapshot = [usageRows('brain_call_days'), usageRows('brain_item_days')];

    usageCall(['sections' => [$item->id => ['b']]]);
    $prefix = 'insert into '.DB::getQueryGrammar()->wrapTable('brain_item_days');
    $isFailing = true;
    DB::connection()->beforeExecuting(static function (string $query) use ($prefix, &$isFailing): void {
        if ($isFailing && str_starts_with($query, $prefix)) {
            throw new RuntimeException('Interrupted.');
        }
    });

    expect(fn () => rollUpUsage())->toThrow(RuntimeException::class, 'Interrupted.')
        ->and([usageRows('brain_call_days'), usageRows('brain_item_days')])->toBe($snapshot);

    $isFailing = false;
    expect(rollUpUsage())->toBe(1)->and(DB::table('brain_call_days')->sum('calls'))->toEqual(2);
});

it('prunes calls after 13 months and totals after 25 months and keeps the boundary day', function (): void {
    $expired = usageCall(['called_at' => '2025-11-21 23:59:59', 'rolled_up_at' => now()]);
    $boundary = usageCall(['called_at' => '2025-11-22 00:00:00', 'rolled_up_at' => now()]);
    $uncounted = usageCall(['called_at' => '2025-11-21 23:59:59']);
    foreach (['2024-11-21', '2024-11-22', '2025-11-21'] as $day) {
        DB::table('brain_call_days')->insert([
            'day' => $day, 'bucket' => 'b', 'organisation_id' => $this->organisation->id, 'operation' => 'context', 'calls' => 1, 'tasks' => 0,
            'governing_calls' => 0, 'evidence_calls' => 0, 'empty_calls' => 1, 'relevance_measured_calls' => 0, 'low_relevance_calls' => 0,
        ]);
    }

    $this->artisan('instituta:prune-brain-stats --dry-run')->expectsOutput('Would prune 1 brain calls and 1 daily totals.')->assertSuccessful();
    expect(ContractCall::query()->count())->toBe(3);
    $this->artisan('instituta:prune-brain-stats')->expectsOutput('Pruned 1 brain calls and 1 daily totals.')->assertSuccessful();

    expect(ContractCall::query()->pluck('id')->all())->toEqualCanonicalizing([$boundary->id, $uncounted->id])
        ->and($expired->fresh())->toBeNull()
        ->and(DB::table('brain_call_days')->orderBy('day')->pluck('day')->all())->toBe(['2024-11-22', '2025-11-21']);
});

it('indexes every daily lookup and schedules both jobs', function (): void {
    $leading = fn (string $table) => collect(Schema::getIndexes($table))->map(fn (array $index): string => implode(',', $index['columns']));

    expect($leading('contract_calls'))->toContain('called_at', 'organisation_id,rolled_up_at', 'target_product_id')
        ->and($leading('brain_call_days'))->toContain('day,bucket', 'organisation_id,day', 'product_id,day')
        ->and($leading('brain_item_days'))->toContain('item_id,day,section_key', 'organisation_id,day', 'day');
    $this->artisan('schedule:list')->expectsOutputToContain('instituta:roll-up-brain-stats')->assertSuccessful();
    $this->artisan('schedule:list')->expectsOutputToContain('instituta:prune-brain-stats')->assertSuccessful();
});

it('counts a delivery only after the response transaction commits', function (): void {
    $lesson = usageLesson(usageItem());
    $session = AgentSession::factory()->create()->id;

    DB::beginTransaction();
    expect(app(RecordAgentLessonDeliveryAction::class)->execute($lesson, $session))->toBeTrue()
        ->and(usageRows('brain_item_days'))->toBe([]);
    DB::commit();

    expect(usageRows('brain_item_days'))->toHaveCount(1)
        ->and(usageRows('brain_item_days')[0]['lesson_deliveries'])->toBe(1);
});

it('stops claiming when a parallel request of the session holds the claim', function (): void {
    $lesson = usageLesson(usageItem());
    $session = AgentSession::factory()->create()->id;
    // The connection outlives the test, so the hook only blocks while this test runs.
    $isBlocking = true;
    DB::connection()->beforeExecuting(static function (string $sql) use (&$isBlocking): void {
        if ($isBlocking && str_starts_with(strtolower($sql), 'insert') && str_contains($sql, 'agent_lesson_deliveries')) {
            throw new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction');
        }
    });

    DB::beginTransaction();
    expect(app(RecordAgentLessonDeliveryAction::class)->execute($lesson, $session))->toBeNull()
        ->and(DB::transactionLevel())->toBe(2);
    DB::rollBack();
    $isBlocking = false;
    $this->assertDatabaseEmpty('agent_lesson_deliveries');
});

it('counts a delivery in the rollup when its total fails after the claim commits, and only once', function (): void {
    $lesson = usageLesson(usageItem());
    $session = AgentSession::factory()->create()->id;
    $isFailing = true;
    DB::connection()->beforeExecuting(static function (string $sql) use (&$isFailing): void {
        if ($isFailing && str_starts_with(strtolower($sql), 'insert') && str_contains($sql, 'brain_item_days')) {
            throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        }
    });

    DB::beginTransaction();
    expect(app(RecordAgentLessonDeliveryAction::class)->execute($lesson, $session))->toBeTrue();
    DB::commit();
    $isFailing = false;
    expect(usageRows('brain_item_days'))->toBe([])
        ->and(DB::table('agent_lesson_deliveries')->value('is_count_pending'))->toBeTruthy();

    rollUpUsage();
    rollUpUsage();
    expect(usageRows('brain_item_days'))->toHaveCount(1)
        ->and(usageRows('brain_item_days')[0]['lesson_deliveries'])->toBe(1)
        ->and(DB::table('agent_lesson_deliveries')->value('is_count_pending'))->toBeFalsy();
});

it('counts a pending delivery before pruning its session, and keeps the session when counting fails', function (): void {
    $lesson = usageLesson(usageItem());
    $sessions = [AgentSession::factory()->create()->id, AgentSession::factory()->create()->id];
    $isFailing = true;
    DB::connection()->beforeExecuting(static function (string $sql) use (&$isFailing): void {
        if ($isFailing && str_starts_with(strtolower($sql), 'insert') && str_contains($sql, 'brain_item_days')) {
            throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        }
    });
    foreach ($sessions as $session) {
        DB::beginTransaction();
        app(RecordAgentLessonDeliveryAction::class)->execute($lesson, $session);
        DB::commit();
    }
    AgentSession::query()->whereKey($sessions)->update(['invalidated_at' => now()]);

    // The totals still fail: the sessions and their pending counts stay for a later run.
    app(PruneVaultHistoryAction::class)->execute(false);
    expect(AgentSession::query()->whereKey($sessions)->count())->toBe(2)
        ->and(usageRows('brain_item_days'))->toBe([]);

    $isFailing = false;
    app(PruneVaultHistoryAction::class)->execute(false);
    expect(AgentSession::query()->whereKey($sessions)->count())->toBe(0)
        ->and(usageRows('brain_item_days'))->toHaveCount(1)
        ->and(usageRows('brain_item_days')[0]['lesson_deliveries'])->toBe(2);
});
