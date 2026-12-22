<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\PublishVaultSnapshotAction;
use App\Actions\RollUpBrainUsageAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\BrainClientTypeEnum;
use App\Enums\BrainResultKindEnum;
use App\Models\AgentLesson;
use App\Models\AgentSession;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\ContractCall;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Models\VaultVersion;
use App\Services\AgentLessonService;
use App\Services\BrainRequestScopeService;
use App\Services\IndexedContractService;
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

function rollUpUsage(): int
{
    return app(RollUpBrainUsageAction::class)->execute();
}

/** @return list<array<string, mixed>> */
function usageRows(string $table): array
{
    return DB::table($table)->orderBy('day')->get()->map(fn (object $row): array => (array) $row)->all();
}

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
    $session = $call('instituta_context', ['q' => $question, 'product_id' => $this->product->id])->json('result.structuredContent.session');
    $call('instituta_context', ['q' => $question, 'session' => $session]);
    $call('instituta_search', ['q' => $question, 'session' => $session]);
    $call('instituta_read', ['id' => $item->id, 'anchor' => $section->anchor, 'session' => $session]);
    $call('instituta_read', ['id' => $item->id]);
    $call('instituta_read', ['sections' => [['item' => $item->id, 'anchor' => 'caller-text'], ['item' => $item->id, 'anchor' => $section->anchor]]]);
    $call('instituta_read', ['id' => $item->id, 'anchor' => 'caller-text']);

    $rows = ContractCall::query()->orderBy('id')->get();
    expect($rows)->toHaveCount(7)
        ->and($rows->pluck('client_type')->unique()->all())->toBe([BrainClientTypeEnum::Claude])
        ->and($rows->pluck('agent_session_id')->all())->toBe([$session, $session, $session, $session, null, null, null])
        ->and($rows->pluck('is_task_start')->all())->toBe([true, false, false, false, false, false, false])
        ->and($rows->pluck('sections')->all())->toBe([
            [$item->id => ['refund-window']], [$item->id => ['refund-window']], [$item->id => ['refund-window']],
            [$item->id => ['refund-window']], [$item->id => ['']], [$item->id => ['refund-window']], null,
        ])
        ->and($rows[0]->target_product_id)->toBe($this->product->id)
        ->and($rows[0]->result_kind)->toBeIn([BrainResultKindEnum::Governing, BrainResultKindEnum::Evidence])
        ->and($rows[0]->top_visibility)->toBe(VisibilityEnum::Internal)
        ->and($rows[2]->result_kind)->toBeNull();

    $stored = json_encode($rows->map->getAttributes());
    foreach (['zebrafish', 'Jane', 'thirty days', 'Refund', 'caller-text'] as $text) {
        expect($stored)->not->toContain($text);
    }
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
        ->and($call->is_task_start)->toBeFalse();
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
        'item_id', 'day', 'anchor', 'organisation_id', 'context_hits', 'search_hits', 'read_hits', 'lesson_deliveries',
    ])->and(Schema::getColumnListing('brain_usage_days'))->toEqualCanonicalizing(['day', 'rolled_up_at', 'closed_at']);
});

it('summarises a day by operation, product, client and item', function (): void {
    $item = usageItem();
    $deleted = (string) Str::uuid();
    $shared = ['target_product_id' => $this->product->id, 'activity_type' => 'support', 'top_visibility' => 'internal'];
    usageCall([...$shared, 'result_kind' => 'governing', 'is_low_relevance' => false, 'is_task_start' => true, 'sections' => [$item->id => ['a', 'b'], $deleted => ['x']]]);
    usageCall([...$shared, 'result_kind' => 'evidence', 'is_low_relevance' => true, 'sections' => [$item->id => ['a']]]);
    usageCall([...$shared, 'result_kind' => 'empty']);
    usageCall(['tool_or_endpoint' => 'instituta_search', 'client_type' => 'codex', 'sections' => [$item->id => ['a']]]);
    usageCall(['tool_or_endpoint' => 'instituta_get', 'sections' => [$item->id => ['']]]);
    usageCall(['tool_or_endpoint' => 'instituta_outline']);
    // Not counted: a read that found nothing, other tools, another day.
    usageCall(['tool_or_endpoint' => 'instituta_get', 'sections' => null]);
    usageCall(['tool_or_endpoint' => 'instituta_health']);
    usageCall(['called_at' => '2026-12-23 00:00:00']);

    expect(rollUpUsage())->toBe(1);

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

    $items = collect(usageRows('brain_item_days'))->keyBy('anchor');
    expect($items->keys()->sort()->values()->all())->toBe(['', 'a', 'b'])
        ->and($items['a'])->toMatchArray(['item_id' => $item->id, 'context_hits' => 2, 'search_hits' => 1, 'read_hits' => 0, 'lesson_deliveries' => 0])
        ->and($items[''])->toMatchArray(['context_hits' => 0, 'read_hits' => 1]);
});

it('counts each lesson delivery on the lesson item', function (): void {
    $item = usageItem();
    $lesson = new AgentLesson;
    $lesson->forceFill([
        'id' => (string) Str::uuid(),
        'organisation_id' => $this->organisation->id, 'product_id' => $this->product->id, 'source_id' => $item->source_id,
        'proposal_id' => Proposal::factory()->create(['organisation_id' => $this->organisation->id])->id, 'item_id' => $item->id,
        'activity_type' => 'support', 'outcome_kind' => 'mistake', 'situation' => 's', 'what_happened' => 'w', 'takeaway' => 't',
        'scope' => ['product_id' => $this->product->id], 'expires_at' => now()->addDay(),
    ])->save();
    foreach (['2026-12-22 09:00:00', '2026-12-22 09:30:00', '2026-12-21 23:59:59'] as $deliveredAt) {
        DB::table('agent_lesson_deliveries')->insert([
            'lesson_id' => $lesson->id, 'agent_session_id' => AgentSession::factory()->create()->id, 'product_id' => $this->product->id,
            'activity_type' => 'support', 'delivered_at' => $deliveredAt,
        ]);
    }

    rollUpUsage();

    expect(usageRows('brain_item_days'))->toHaveCount(1)
        ->and(usageRows('brain_item_days')[0])->toMatchArray(['anchor' => AgentLessonService::ANCHOR, 'context_hits' => 0, 'lesson_deliveries' => 2]);
});

it('reads a day in batches without losing calls that share a second', function (): void {
    $template = usageCall()->getAttributes();
    ContractCall::query()->delete();
    foreach (range(1, 5) as $batch) {
        ContractCall::query()->insert(array_map(static fn (int $call): array => [...$template, 'id' => (string) Str::uuid(),
            'called_at' => $call % 2 === 0 ? '2026-12-22 08:00:00' : '2026-12-22 08:00:01'], range(1, 420)));
    }

    DB::enableQueryLog();
    rollUpUsage();
    $reads = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => str_contains($query, 'tool_or_endpoint'));

    expect(usageRows('brain_call_days')[0]['calls'])->toBe(2100)
        ->and($reads)->toHaveCount(3);
});

it('gives the same totals after repeated runs and after missed days as after one clean run', function (): void {
    $item = usageItem();
    foreach (['2026-12-20 12:00:00', '2026-12-22 08:00:00'] as $calledAt) {
        usageCall(['called_at' => $calledAt, 'sections' => [$item->id => ['a']]]);
    }

    expect(rollUpUsage())->toBe(3);
    $snapshot = [usageRows('brain_call_days'), usageRows('brain_item_days')];
    expect(rollUpUsage())->toBe(1)
        ->and([usageRows('brain_call_days'), usageRows('brain_item_days')])->toBe($snapshot)
        ->and(DB::table('brain_usage_days')->orderBy('day')->pluck('closed_at', 'day')->map(fn ($closed): bool => $closed !== null)->all())
        ->toBe(['2026-12-20' => true, '2026-12-21' => true, '2026-12-22' => false]);

    // A call that arrives after the last refresh is counted when the day closes, one hour after midnight.
    usageCall(['called_at' => '2026-12-22 23:59:59']);
    $this->travelTo('2026-12-23 00:30:00');
    rollUpUsage();
    expect(DB::table('brain_usage_days')->where('day', '2026-12-22')->value('closed_at'))->toBeNull();
    $this->travelTo('2026-12-23 01:00:00');
    rollUpUsage();
    expect(DB::table('brain_usage_days')->where('day', '2026-12-22')->value('closed_at'))->not->toBeNull()
        ->and(DB::table('brain_call_days')->where('day', '2026-12-22')->sum('calls'))->toEqual(2);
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

it('keeps the previous totals when a run fails halfway', function (): void {
    $item = usageItem();
    usageCall(['sections' => [$item->id => ['a']]]);
    rollUpUsage();
    $snapshot = [usageRows('brain_call_days'), usageRows('brain_item_days')];

    usageCall(['sections' => [$item->id => ['b']]]);
    $prefix = 'insert into '.DB::getQueryGrammar()->wrapTable('brain_item_days');
    DB::connection()->beforeExecuting(static function (string $query) use ($prefix): void {
        if (str_starts_with($query, $prefix)) {
            throw new RuntimeException('Interrupted.');
        }
    });

    expect(fn () => rollUpUsage())->toThrow(RuntimeException::class, 'Interrupted.')
        ->and([usageRows('brain_call_days'), usageRows('brain_item_days')])->toBe($snapshot);
});

it('prunes calls after 13 months and totals after 25 months and keeps the boundary day', function (): void {
    $expired = usageCall(['called_at' => '2025-11-21 23:59:59']);
    $boundary = usageCall(['called_at' => '2025-11-22 00:00:00']);
    foreach (['2024-11-21', '2024-11-22', '2025-11-21'] as $day) {
        DB::table('brain_usage_days')->insert(['day' => $day, 'rolled_up_at' => now(), 'closed_at' => now()]);
        DB::table('brain_call_days')->insert([
            'day' => $day, 'bucket' => 'b', 'organisation_id' => $this->organisation->id, 'operation' => 'context', 'calls' => 1, 'tasks' => 0,
            'governing_calls' => 0, 'evidence_calls' => 0, 'empty_calls' => 1, 'relevance_measured_calls' => 0, 'low_relevance_calls' => 0,
        ]);
    }

    $this->artisan('instituta:prune-brain-stats --dry-run')->expectsOutput('Would prune 1 brain calls and 2 daily totals.')->assertSuccessful();
    expect(ContractCall::query()->count())->toBe(2);
    $this->artisan('instituta:prune-brain-stats')->expectsOutput('Pruned 1 brain calls and 2 daily totals.')->assertSuccessful();

    expect(ContractCall::query()->pluck('id')->all())->toBe([$boundary->id])
        ->and($expired->fresh())->toBeNull()
        ->and(DB::table('brain_call_days')->orderBy('day')->pluck('day')->all())->toBe(['2024-11-22', '2025-11-21'])
        ->and(DB::table('brain_usage_days')->count())->toBe(2);
});

it('indexes every daily lookup and schedules both jobs', function (): void {
    $leading = fn (string $table) => collect(Schema::getIndexes($table))->map(fn (array $index): string => implode(',', $index['columns']));

    expect($leading('contract_calls'))->toContain('called_at')
        ->and($leading('agent_lesson_deliveries'))->toContain('delivered_at')
        ->and($leading('brain_call_days'))->toContain('day,bucket', 'organisation_id,day', 'product_id,day')
        ->and($leading('brain_item_days'))->toContain('item_id,day,anchor', 'organisation_id,day', 'day');
    $this->artisan('schedule:list')->expectsOutputToContain('instituta:roll-up-brain-stats')->assertSuccessful();
    $this->artisan('schedule:list')->expectsOutputToContain('instituta:prune-brain-stats')->assertSuccessful();
});
