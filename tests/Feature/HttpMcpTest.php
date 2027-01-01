<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\PublishVaultSnapshotAction;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\RuleSeverityEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\RuleExportRequestData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ItemChangeKindEnum;
use App\Enums\QuotaMetricEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Exceptions\McpDatabaseBudgetExhaustedException;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Http\Middleware\LimitMcpDatabaseWorkMiddleware;
use App\Mcp\Resources\InstitutaIdentityResource;
use App\Mcp\Resources\InstitutaItemGraphResource;
use App\Mcp\Resources\InstitutaItemOutlineResource;
use App\Mcp\Resources\InstitutaItemTableResource;
use App\Mcp\Resources\InstitutaResolvedProductResource;
use App\Mcp\Servers\HttpBrainServer;
use App\Mcp\Tools\Http\InstitutaReadTool;
use App\Mcp\Tools\Http\InstitutaSearchTool;
use App\Models\Activity;
use App\Models\Company;
use App\Models\ContextFreeze;
use App\Models\ContractCall;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\ItemChange;
use App\Models\ItemLink;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\QuotaUsage;
use App\Models\Source;
use App\Models\StructuredRow;
use App\Models\StructuredTable;
use App\Models\VaultVersion;
use App\Services\AgentLessonRecallService;
use App\Services\ApiKeyEffectiveAccessService;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\BrainRequestScopeService;
use App\Services\IndexedContractService;
use App\Services\Mcp\McpDatabaseBudgetService;
use App\Services\QuotaEnforcementService;
use App\Services\SourceSyncService;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\Fluent\AssertableJson;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Embeddings;
use Laravel\Mcp\Enums\ProtocolVersion;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Facades\Mcp;
use Qiick\Access\Resources\WriteResourceGrantAction;
use Tests\Support\ExpectedFailureTestServer;
use Tests\Support\McpOutputSchemaAssertions;

function mcpHeaders(): array
{
    return [
        'Authorization' => 'Bearer unused',
        'Accept' => 'application/json, text/event-stream',
        'Content-Type' => 'application/json',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25'];
}

/** @param array<string, mixed> $parameters */
function mcpHttpCall(string $plainKey, string $method, array $parameters): TestResponse
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $parameters], [...mcpHeaders(), 'Authorization' => 'Bearer '.$plainKey]);
}

it('links to authorised resources without putting indexed text in prompt messages', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $product = $seed['product'];
    $item = Item::factory()->for($product)->create([
        'organisation_id' => $seed['org']->id,
        'company_id' => $product->company_id,
        'source_id' => $seed['source']->id,
        'resolution_key' => 'workshop.reference',
        'summary' => 'Workshop reference marker',
    ]);
    ItemSection::factory()->for($item)->create(['heading' => 'Workshop reference marker', 'markdown' => 'Workshop reference marker']);

    foreach ([
        'instituta_product_context' => [['product_id' => $product->id, 'area' => 'support'], 'instituta://products/'.$product->id.'/resolved'],
        'instituta_propose_change' => [['item' => $item->id], 'instituta://items/'.$item->id.'/outline'],
    ] as $name => [$arguments, $uri]) {
        $messages = mcpHttpCall($seed['plain'], 'prompts/get', ['name' => $name, 'arguments' => $arguments])
            ->assertOk()->assertJsonCount(2, 'result.messages')->assertJsonPath('result.messages.0.role', 'user')
            ->assertJsonPath('result.messages.1.content.type', 'resource_link')->assertJsonPath('result.messages.1.content.uri', $uri)
            ->json('result.messages');
        expect(json_encode($messages, JSON_THROW_ON_ERROR))->not->toContain('Workshop reference marker');
        $resource = mcpHttpCall($seed['plain'], 'resources/read', ['uri' => $uri])->assertOk()->json('result.contents.0.text');
        expect($resource)->toContain('Workshop reference marker', '"trust":"untrusted"');
        if ($name === 'instituta_product_context') {
            expect(json_decode($resource, true, flags: JSON_THROW_ON_ERROR)['entries'][0]['authority'])
                ->toBe('evidence');
        }
    }
});

it('discovers and validates product selectors without disclosing inaccessible products', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $other = Product::factory()->create();
    $identity = mcpHttpCall($seed['plain'], 'resources/read', ['uri' => 'instituta://me'])->assertOk()
        ->json('result.contents.0.text');
    expect(json_decode($identity, true, flags: JSON_THROW_ON_ERROR)['products'])->toBe([
        ['id' => $seed['product']->id, 'name' => $seed['product']->name, 'slug' => $seed['product']->slug],
    ]);

    foreach (['instituta_search', 'instituta_context'] as $tool) {
        DB::connection()->enableQueryLog();
        DB::connection()->flushQueryLog();
        mcpHttpCall($seed['plain'], 'tools/call', ['name' => $tool, 'arguments' => ['q' => 'refund policy', 'product_id' => $seed['product']->id]])
            ->assertOk()->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.product_id', $seed['product']->id);
        $inheritedProductQueries = collect(DB::connection()->getQueryLog())->pluck('query')
            ->filter(fn (string $query): bool => str_contains($query, 'item_products'));
        DB::connection()->disableQueryLog();
        expect($inheritedProductQueries)->toBeEmpty();

        foreach ([$other->id, (string) Str::uuid(), $seed['product']->slug] as $selector) {
            mcpHttpCall($seed['plain'], 'tools/call', ['name' => $tool, 'arguments' => ['q' => 'refund policy', 'product_id' => $selector]])
                ->assertOk()->assertJsonPath('result.isError', true)
                ->assertJsonPath('result.content.0.text', '[validation_failed] Use a visible product UUID from instituta://me, not a name or slug. This connection sees 1: '.$seed['product']->slug.' '.$seed['product']->id.'. If yours is missing, leave product_id out, or ask the person for a connection that covers the client of that product.');
        }
    }
});

it('finds singular-only and plural-only sections with either form of a keyword', function (): void {
    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false]);
    $seed = seedOwnerKey();
    $singular = Item::factory()->for($seed['source'])->create([
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'title' => 'Warehouse dispatch',
    ]);
    $plural = Item::factory()->for($seed['source'])->create([
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'title' => 'Warehouse intake',
    ]);
    ItemSection::factory()->for($singular)->create(['heading' => 'Dispatch', 'body' => 'Confirm the delivery before closing the ledger.']);
    ItemSection::factory()->for($plural)->create(['heading' => 'Intake', 'body' => 'Review deliveries before opening the gate.']);

    foreach (['delivery', 'deliveries'] as $query) {
        $results = mcpHttpCall($seed['plain'], 'tools/call', [
            'name' => 'instituta_search', 'arguments' => ['q' => $query],
        ])->assertOk()->assertJsonPath('result.isError', false)->json('result.structuredContent.results');

        expect(array_column($results, 'id'))->toEqualCanonicalizing([$singular->id, $plural->id]);
    }
});

it('groups search hits per item with its metadata once and reports a clamped limit', function (): void {
    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false]);
    $seed = seedOwnerKey();
    $item = Item::factory()->for($seed['source'])->create([
        'company_id' => $seed['company']->id, 'product_id' => $seed['product']->id, 'title' => 'Warehouse dispatch',
    ]);
    foreach (['dispatch' => 'Confirm the delivery before closing the ledger.', 'dispatch/late' => 'A late delivery needs a note.'] as $position => $body) {
        ItemSection::factory()->for($item)->create(['anchor' => $position, 'heading' => $position, 'body' => $body, 'markdown' => $body]);
    }
    $search = fn (array $arguments): array => mcpHttpCall($seed['plain'], 'tools/call', [
        'name' => 'instituta_search', 'arguments' => ['q' => 'delivery', ...$arguments],
    ])->assertOk()->assertJsonPath('result.isError', false)->json('result.structuredContent');

    $clamped = $search(['limit' => 500]);
    expect($clamped)->toMatchArray(['limit' => IndexedContractService::MAX_SEARCH_HITS, 'requested_limit' => 500])
        ->and($clamped['results'])->toHaveCount(1)
        ->and($clamped['results'][0])->toMatchArray(['id' => $item->id, 'title' => 'Warehouse dispatch', 'product_id' => $seed['product']->id])
        ->and($clamped['results'][0]['citation'])->not->toHaveKey('section')
        ->and(array_column($clamped['results'][0]['hits'], 'anchor'))->toEqualCanonicalizing(['dispatch', 'dispatch/late']);
    foreach ($clamped['results'][0]['hits'] as $hit) {
        expect($hit)->toHaveKeys(['anchor', 'heading', 'snippet', 'authority', 'status', 'token_estimate', 'score'])
            ->not->toHaveKeys(['id', 'title', 'summary', 'stable_key', 'citation', 'trust']);
    }
    expect($search([]))->toMatchArray(['limit' => 20])->not->toHaveKey('requested_limit');

    $tools = array_column(mcpHttpCall($seed['plain'], 'tools/list', [])->assertOk()->json('result.tools'), null, 'name');
    $result = $tools['instituta_search']['outputSchema']['properties']['results']['items'];
    $hitProperties = $result['properties']['hits']['items']['properties'];
    expect($result['properties'])->toHaveKey('product_id')
        ->and($result['required'])->toContain('product_id', 'hits')
        ->and($hitProperties)->toHaveKeys(['token_estimate', 'match'])
        ->and($hitProperties['match']['enum'])->toBe(['keyword', 'semantic', 'both'])
        ->and($result['properties']['hits']['items']['required'])->toContain('token_estimate');
});

it('marks a partial match to a refund-policy question and identifies a query with no matches', function (): void {
    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false]);
    $seed = seedOwnerKey();
    $seed['source']->update(['maximum_trust_level' => TrustLevelEnum::Authoritative, 'trust_level' => TrustLevelEnum::Authoritative]);
    $item = Item::factory()->for($seed['source'])->create([
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'title' => 'Warehouse policy',
        'type' => 'rule',
        'severity' => 'must',
        'trust_level' => TrustLevelEnum::Authoritative,
    ]);
    ItemSection::factory()->for($item)->create(['heading' => 'Stock policy', 'body' => 'Our policy is to count the stock weekly.']);

    foreach (['instituta_search' => 'results', 'instituta_context' => 'sections'] as $tool => $field) {
        $partial = mcpHttpCall($seed['plain'], 'tools/call', ['name' => $tool, 'arguments' => ['q' => 'What is our refund policy?', 'product_id' => $seed['product']->id]])
            ->assertOk()->assertJsonPath('result.isError', false)
            ->assertJsonCount(1, 'result.structuredContent.'.$field)
            ->assertJsonPath('result.structuredContent.message', 'Low relevance. Each result matches at most one query word.');
        if ($tool === 'instituta_context') {
            $partial->assertJsonPath('result.structuredContent.rules', [])
                ->assertJsonPath('result.structuredContent.sections.0.authority', 'governing');
            mcpHttpCall($seed['plain'], 'tools/call', ['name' => $tool, 'arguments' => ['q' => 'stock policy', 'product_id' => $seed['product']->id]])
                ->assertJsonPath('result.structuredContent.rules.0.item', $item->id);
        }
        mcpHttpCall($seed['plain'], 'tools/call', ['name' => $tool, 'arguments' => ['q' => 'refund schedule']])
            ->assertOk()->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.'.$field, [])
            ->assertJsonPath('result.structuredContent.message', 'No relevant results found.');
    }
});

it('reads whole items with Markdown as the only section text unless full is requested', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $item = Item::factory()->for($seed['source'])->create([
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
    ]);
    $section = ItemSection::factory()->for($item)->create(['markdown' => "## Evidence\n\nCheck the timestamp."]);

    $read = fn (array $arguments): TestResponse => mcpHttpCall($seed['plain'], 'tools/call', [
        'name' => 'instituta_read', 'arguments' => ['id' => $item->id, ...$arguments],
    ])->assertOk()->assertJsonPath('result.isError', false);

    $full = $read(['format' => 'full'])->json('result.structuredContent.item.sections.0');
    $itemResponse = $read([])->json('result.structuredContent.item');
    $compact = $itemResponse['sections'][0];
    expect($compact)->toMatchArray(['markdown' => $section->markdown, 'section_hash' => $full['section_hash']])
        ->not->toHaveKey('body')
        ->not->toHaveKey('blocks')
        ->and($read(['format' => 'markdown'])->json('result.structuredContent.item'))->toBe($itemResponse);
    expect($itemResponse['response_token_estimate'])->toBeGreaterThan($compact['token_estimate']);
    expect($full)->toHaveKeys(['body', 'markdown', 'blocks']);
    mcpHttpCall($seed['plain'], 'tools/call', ['name' => 'instituta_read', 'arguments' => ['id' => $item->id, 'format' => 'plain']])
        ->assertJsonPath('result.isError', true)->assertJsonPath('result.content.0.text', '[validation_failed] format must be markdown or full.');
});

it('offers child and recovery anchors only for readable MCP section requests', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $item = Item::factory()->for($seed['source'])->create([
        'company_id' => $seed['company']->id, 'product_id' => $seed['product']->id,
    ]);
    foreach (['parent', 'parent/child', 'other'] as $position => $anchor) {
        ItemSection::factory()->for($item)->create(['anchor' => $anchor, 'position' => $position]);
    }
    $read = fn (array $arguments): TestResponse => mcpHttpCall($seed['plain'], 'tools/call', [
        'name' => 'instituta_read', 'arguments' => $arguments,
    ])->assertOk()->assertJsonPath('result.isError', false);

    $read(['id' => $item->id, 'anchor' => 'parent'])->assertJsonPath('result.structuredContent.section.child_anchors', ['parent/child']);
    $read(['id' => $item->id, 'anchor' => 'typo'])->assertJsonPath('result.structuredContent.section', null)
        ->assertJsonPath('result.structuredContent.available_anchors', ['parent', 'parent/child', 'other']);

    $other = Item::factory()->create();
    ItemSection::factory()->for($other)->create(['anchor' => 'hidden-anchor']);
    $read(['sections' => [
        ['item' => $item->id, 'anchor' => 'parent'], ['item' => $item->id, 'anchor' => 'typo'], ['item' => $other->id, 'anchor' => 'typo'],
    ]])->assertJsonPath('result.structuredContent.sections.0.section.child_anchors', ['parent/child'])
        ->assertJsonPath('result.structuredContent.sections.1.available_anchors', ['parent', 'parent/child', 'other'])
        ->assertJsonPath('result.structuredContent.sections.2.error', 'not_found')
        ->assertJsonMissingPath('result.structuredContent.sections.2.available_anchors')->assertDontSee('hidden-anchor');
    mcpHttpCall($seed['plain'], 'tools/call', ['name' => 'instituta_read', 'arguments' => ['id' => $other->id, 'anchor' => 'typo']])
        ->assertOk()->assertJsonPath('result.isError', true)->assertJsonPath('result._meta.instituta/error.code', 'not_found')
        ->assertDontSee('hidden-anchor');
});

it('keeps policy authority and citations consistent through a product session', function (): void {
    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false]);
    $seed = seedOwnerKey();
    $product = $seed['product'];
    $otherProduct = Product::factory()->for($seed['company'])->create();
    $source = Source::factory()->for($seed['org'])->create(['trust_level' => TrustLevelEnum::Authoritative]);
    $query = 'renewal approval procedure';
    $policies = [];
    foreach (['fleet' => [], 'selected' => ['product' => $product->slug], 'other' => ['product' => $otherProduct->slug]] as $name => $frontmatter) {
        $item = createExportRule($source, $name.'-renewal', [
            'title' => $query,
            'summary' => $query,
            'resolution_key' => 'renewal.approval',
            'frontmatter' => $frontmatter,
        ]);
        $item->sections()->delete();
        $policies[$name] = ItemSection::factory()->for($item)->create(['heading' => $query, 'markdown' => "## Renewal approval procedure\n\nRecord the approval before renewal."]);
    }

    $vault = VaultVersion::factory()->for($seed['org'])->create(['sequence' => 1]);
    app(PublishVaultSnapshotAction::class)->writeRevisions($vault, array_values(array_map(
        static fn (ItemSection $section): string => $section->item_id,
        $policies,
    )));
    $call = fn (string $name, array $arguments): TestResponse => mcpHttpCall($seed['plain'], 'tools/call', compact('name', 'arguments'))
        ->assertOk()->assertJsonPath('result.isError', false);

    $selected = $policies['selected'];
    $context = $call('instituta_context', ['q' => $query, 'product_id' => $product->id, 'activity_type' => 'coding'])
        ->assertJsonPath('result.structuredContent.rules.0.item', $selected->item_id)
        ->assertJsonPath('result.structuredContent.sections.0.authority', 'governing')
        ->json('result.structuredContent');
    $session = $context['session'];
    $revision = $context['rules'][0]['citation']['revision_id'];
    expect($context['sections'][0]['citation']['revision_id'])->toBe($revision)
        ->and($context['resolved'][0]['citation']['revision_id'])->toBe($revision)
        ->and($context['rules'][0]['citation'])->not->toHaveKeys(['source', 'uri'])
        ->and($context['resolved'][0]['citation'])->not->toHaveKey('uri');

    $search = $call('instituta_search', ['q' => $query, 'session' => $session])
        ->assertJsonPath('result.structuredContent.product_id', $product->id)
        ->json('result.structuredContent.results');
    $searchByItem = array_column($search, null, 'id');
    expect($searchByItem[$selected->item_id]['hits'][0])->toMatchArray(['authority' => 'governing'])
        ->and($searchByItem[$selected->item_id]['citation']['revision_id'])->toBe($revision)
        ->and($searchByItem[$policies['fleet']->item_id])->toMatchArray(['overridden_for_product' => true])
        ->and($searchByItem[$policies['fleet']->item_id]['hits'][0])->toMatchArray(['authority' => 'evidence'])
        ->and($searchByItem)->not->toHaveKey($policies['other']->item_id);

    $call('instituta_check', ['action_description' => $query, 'session' => $session])
        ->assertJsonPath('result.structuredContent.session', $session)
        ->assertJsonPath('result.structuredContent.product_id', $product->id)
        ->assertJsonPath('result.structuredContent.rules.0.citation.revision_id', $revision)
        ->assertJsonPath('result.structuredContent.lessons_reason', fn (string $reason): bool => $reason !== 'product_required');

    $call('instituta_read', ['id' => $selected->item_id, 'session' => $session])
        ->assertJsonPath('result.structuredContent.item.sections.0.authority', 'governing');
    $call('instituta_read', ['id' => $selected->item_id, 'anchor' => $selected->anchor, 'session' => $session])
        ->assertJsonPath('result.structuredContent.section.authority', 'governing')
        ->assertJsonPath('result.structuredContent.section.citation', fn (array $citation): bool => array_diff_key($citation, array_flip(['source', 'uri'])) === $context['sections'][0]['citation']);
    $call('instituta_read', ['id' => $selected->item_id, 'anchor' => $selected->anchor])
        ->assertJsonPath('result.structuredContent.section.authority', 'evidence');

    $selected->item()->update(['resolution_key' => 'renewal.revised']);
    $call('instituta_read', ['id' => $policies['fleet']->item_id, 'anchor' => $policies['fleet']->anchor, 'session' => $session])
        ->assertJsonPath('result.structuredContent.section.overridden_for_product', true);

    $batch = $call('instituta_read', ['session' => $session, 'sections' => array_values(array_map(
        static fn (ItemSection $section): array => ['item' => $section->item_id, 'anchor' => $section->anchor],
        $policies,
    ))])->json('result.structuredContent.sections');
    expect(array_column(array_column($batch, 'section'), 'authority'))->toBe(['evidence', 'governing', 'evidence'])
        ->and($batch[0]['section']['overridden_for_product'])->toBeTrue();

    $policies['other']->update(['markdown' => 'This change was made after the session opened.']);
    $wide = ['session' => $session, 'all_products' => true];
    $wideSearch = $call('instituta_search', [...$wide, 'q' => $query])
        ->assertJsonPath('result.structuredContent.product_id', null)
        ->json('result.structuredContent.results');
    expect(array_column($wideSearch, null, 'id'))->toHaveKey($policies['other']->item_id)
        ->and(array_column($wideSearch, null, 'id')[$policies['fleet']->item_id]['hits'][0]['authority'])->toBe('governing');
    $call('instituta_check', [...$wide, 'action_description' => $query])
        ->assertJsonPath('result.structuredContent.session', $session)
        ->assertJsonMissingPath('result.structuredContent.product_id')
        ->assertJsonPath('result.structuredContent.rules.0.item', $policies['fleet']->item_id);
    $call('instituta_read', [...$wide, 'sections' => [
        ['item' => $selected->item_id, 'anchor' => $selected->anchor],
        ['item' => $policies['other']->item_id, 'anchor' => $policies['other']->anchor],
    ]])->assertJsonMissingPath('result.structuredContent.product_id')
        ->assertJsonPath('result.structuredContent.sections.0.section.authority', 'evidence')
        ->assertJsonPath('result.structuredContent.sections.1.section.markdown', "## Renewal approval procedure\n\nRecord the approval before renewal.");
    $call('instituta_search', ['session' => $session, 'q' => $query, 'all_products' => false])
        ->assertJsonPath('result.structuredContent.product_id', $product->id);

    foreach ([
        'instituta_search' => ['q' => $query],
        'instituta_check' => ['action_description' => $query],
        'instituta_read' => ['id' => $selected->item_id],
    ] as $name => $arguments) {
        mcpHttpCall($seed['plain'], 'tools/call', ['name' => $name, 'arguments' => [
            ...$wide, ...$arguments, 'product_id' => $product->id,
        ]])->assertOk()->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', '[validation_failed] Use all_products without product_id.');
    }

    $otherSession = $call('instituta_check', ['action_description' => $query, 'product_id' => $otherProduct->id])
        ->json('result.structuredContent.session');
    $call('instituta_read', ['id' => $policies['other']->item_id, 'session' => $otherSession])
        ->assertJsonPath('result.structuredContent.item.sections.0.authority', 'governing');
});

it('uses the credential product for exact reads without a session', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $productId = $seed['product']->id;
    $seed['source']->update(['trust_level' => TrustLevelEnum::Authoritative]);
    $rule = createExportRule($seed['source'], 'shipment-approval');
    $section = ItemSection::factory()->for($rule)->create();
    $vault = VaultVersion::factory()->for($seed['org'])->create(['sequence' => 1]);
    app(PublishVaultSnapshotAction::class)->writeRevisions($vault, [$rule->id]);
    $key = app(CreateApiKeyAction::class)->execute(
        principal: $seed['principal'],
        name: 'product reader',
        scopeType: ScopeTypeEnum::Product,
        scopeId: $productId,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
        expiresAt: now()->addDay(),
    );
    $call = fn (array $arguments): TestResponse => mcpHttpCall($key['plain'], 'tools/call', [
        'name' => 'instituta_read',
        'arguments' => $arguments,
    ])->assertOk();

    foreach ([[], ['as_of' => $vault->label]] as $pin) {
        $call([...$pin, 'id' => $rule->id, 'anchor' => $section->anchor])
            ->assertJsonPath('result.structuredContent.product_id', $productId)
            ->assertJsonPath('result.structuredContent.section.authority', 'governing');
    }

    $missing = $call(['id' => (string) Str::uuid7()])->json('result');
    expect($missing['isError'])->toBeTrue()
        ->and($missing['content'][0]['text'])->toStartWith('[not_found] No readable item has this id.');
    foreach ([['id' => 'rules/missing.md', 'anchor' => 'intro'], ['id' => 'rules/missing.md', 'view' => 'outline']] as $arguments) {
        $call($arguments)->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', $missing['content'][0]['text']);
    }

    foreach ([
        'instituta_read' => ['id' => $rule->id],
        'instituta_search' => ['q' => 'shipment approval'],
        'instituta_check' => ['action_description' => 'Approve a shipment'],
    ] as $name => $arguments) {
        mcpHttpCall($key['plain'], 'tools/call', ['name' => $name, 'arguments' => [...$arguments, 'all_products' => true]])
            ->assertOk()->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', '[validation_failed] all_products requires an organisation or client credential.');
    }
});

it('bounds both sides of the authorization proof for a pinned product UUID', function (): void {
    if (! in_array(DB::getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('This regression checks the MySQL and PostgreSQL authorization plans.');
    }

    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $rule = createExportRule($seed['source'], 'pinned-uuid-read', ['resolution_key' => null]);
    $section = ItemSection::factory()->for($rule)->create();
    $vault = VaultVersion::factory()->for($seed['org'])->create(['sequence' => 1]);
    app(PublishVaultSnapshotAction::class)->writeRevisions($vault, [$rule->id]);
    $key = app(CreateApiKeyAction::class)->execute(
        principal: $seed['principal'],
        name: 'product reader',
        scopeType: ScopeTypeEnum::Product,
        scopeId: $seed['product']->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
        expiresAt: now()->addDay(),
    );
    $connection = DB::connection();
    $connection->enableQueryLog();

    try {
        mcpHttpCall($key['plain'], 'tools/call', [
            'name' => 'instituta_read',
            'arguments' => ['as_of' => $vault->label, 'id' => $rule->id, 'anchor' => $section->anchor],
        ])->assertOk()->assertJsonPath('result.structuredContent.section.anchor', $section->anchor);
        $statements = $connection->getQueryLog();
        $revisionReads = array_values(array_filter($statements,
            static fn (array $statement): bool => str_contains($statement['query'], 'vault_version_items')
                && str_contains($statement['query'], 'brain_scoped_item_revisions')));
        $pinLookups = array_filter($statements, static fn (array $statement): bool => str_contains($statement['query'], 'vault_version_items')
            && ! str_contains($statement['query'], 'brain_scoped_item_revisions'));
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    // The CTEs must receive the IDs before the evaluator expands the historical and current memberships.
    expect($pinLookups)->toHaveCount(1)->and($revisionReads)->not->toBeEmpty();
    foreach ($revisionReads as $statement) {
        expect(str_contains($statement['query'], 'WITH brain_item_revisions_candidates AS'))->toBeTrue()
            ->and(str_contains($statement['query'], 'WITH brain_items_candidates AS'))->toBeTrue()
            ->and(str_contains($statement['query'], 'JOIN_PREFIX(vault_version_items)'))->toBeFalse();
    }
});

it('bounds MySQL row reads for product-key references in a published vault', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('The row-read budget measures the MySQL plan.');
    }

    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $product = $seed['product'];
    $items = Item::factory()->for($seed['source'])->count(300)->create([
        'company_id' => $product->company_id,
        'product_id' => $product->id,
        'type' => 'note',
    ]);
    $target = $items->firstOrFail();
    $section = ItemSection::factory()->for($target)->create();
    $vault = VaultVersion::factory()->for($seed['org'])->create(['sequence' => 1]);
    app(PublishVaultSnapshotAction::class)->writeRevisions($vault, $items->modelKeys());
    $key = app(CreateApiKeyAction::class)->execute(
        principal: $seed['principal'],
        name: 'product reader',
        scopeType: ScopeTypeEnum::Product,
        scopeId: $product->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
        expiresAt: now()->addDay(),
    );

    // Measure database work rather than elapsed time so a slower CI host can use the same budget.
    $rowReads = static fn (): int => (int) collect(DB::select("SHOW SESSION STATUS LIKE 'Handler_read%'"))->sum('Value');
    $before = $rowReads();
    mcpHttpCall($key['plain'], 'tools/call', ['name' => 'instituta_read', 'arguments' => [
        'sections' => [
            ['item' => $target->stable_key, 'anchor' => $section->anchor],
            ['item' => 'missing-note.md', 'anchor' => $section->anchor],
        ],
        'as_of' => $vault->label,
    ]])->assertOk()->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.sections.0.section.id', $target->id)
        ->assertJsonPath('result.structuredContent.sections.1.error', 'not_found');

    expect($rowReads() - $before)->toBeLessThan(600);
});

it('offers compact sections and resource views to tool-only clients', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $item = Item::factory()->for($seed['source'])->create([
        'company_id' => $seed['company']->id, 'product_id' => $seed['product']->id,
    ]);
    $section = ItemSection::factory()->for($item)->create(['anchor' => 'opening', 'markdown' => null, 'body' => 'Use the archived checklist.']);
    $schemas = McpOutputSchemaAssertions::fromDiscovery(mcpHttpCall($seed['plain'], 'tools/list', []));
    $call = function (string $name, array $arguments) use ($seed, $schemas): TestResponse {
        $response = mcpHttpCall($seed['plain'], 'tools/call', compact('name', 'arguments'))->assertOk()
            ->assertJsonPath('result.isError', false);
        $schemas->assertOutput($name, $response);

        return $response;
    };
    $resource = fn (string $uri): array => json_decode(mcpHttpCall($seed['plain'], 'resources/read', ['uri' => $uri])
        ->assertOk()->json('result.contents.0.text'), true, flags: JSON_THROW_ON_ERROR);

    $identity = $call('instituta_identity', [])->json('result.structuredContent');
    expect(Arr::pull($identity, 'response_token_estimate'))->toBeInt()->toBeGreaterThan(0)
        ->and($identity)->toBe($resource('instituta://me'));
    expect(ContractCall::query()->where('api_key_id', $seed['key']->id)->pluck('tool_or_endpoint')->all())
        ->toEqualCanonicalizing(['instituta_identity', 'instituta_scopes']);
    $outline = $call('instituta_read', ['id' => $item->id, 'view' => 'outline'])->json('result.structuredContent.outline');
    expect($outline)->toBe($resource('instituta://items/'.$item->id.'/outline'))
        ->and($outline['sections'][0])->not->toHaveKeys(['body', 'markdown']);
    $upperId = strtoupper($item->id);
    $outlineWithProduct = $call('instituta_read', [
        'id' => $upperId,
        'view' => 'outline',
        'product_id' => $seed['product']->id,
    ])->json('result.structuredContent');
    expect($outlineWithProduct['outline']['id'])->toBe($item->id)
        ->and($outlineWithProduct['product_id'])->toBe($seed['product']->id);

    $arguments = ['id' => $item->id, 'anchor' => $section->anchor];
    $default = $call('instituta_read', [...$arguments, 'format' => 'full'])->json('result.structuredContent.section');
    $compact = $call('instituta_read', $arguments)->json('result.structuredContent.section');
    expect($default)->toHaveKeys(['body', 'blocks'])
        ->and($compact)->not->toHaveKey('body')->not->toHaveKey('blocks')
        ->and($compact)->toMatchArray([
            'markdown' => $section->body,
            'content_hash' => $default['content_hash'],
            'section_hash' => $default['section_hash'],
            'authority' => $default['authority'],
            'citation' => [...$default['citation'], 'section' => $section->anchor],
        ]);
    $batch = $call('instituta_read', ['sections' => [
        ['item' => $item->id, 'anchor' => $section->anchor],
        ['item' => $item->id, 'anchor' => 'missing'],
    ]])->json('result.structuredContent.sections');
    expect($batch[0]['section'])->toBe($compact)
        ->and($batch[1])->toMatchArray(['error' => 'not_found', 'available_anchors' => [$section->anchor]]);
});

it('reads and retrieves both indexed sections under code-only headings', function (): void {
    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false]);
    $seed = seedOwnerKey();
    $directory = storage_path('framework/testing/tool-contracts-'.Str::uuid7());
    File::ensureDirectoryExists($directory);

    try {
        $gapsMarkdown = "## `instituta_gaps`\n\nTriage unresolved reports.";
        $readMarkdown = "## `instituta_read`\n\nRetrieve the requested content.";
        File::put($directory.'/tools.md', "# Tool contracts\n\n$gapsMarkdown\n\n$readMarkdown\n");
        $source = $seed['source'];
        $source->update(['local_path' => realpath($directory), 'path' => null]);
        expect(app(SourceSyncService::class)->sync($source))->toMatchArray(['sections_upserted' => 3]);
        $item = Item::query()->where('source_id', $source->id)->sole();

        $call = fn (string $tool, array $arguments): TestResponse => mcpHttpCall($seed['plain'], 'tools/call', [
            'name' => $tool, 'arguments' => $arguments,
        ])->assertOk()->assertJsonPath('result.isError', false);

        $sections = $call('instituta_read', ['id' => $item->id])->json('result.structuredContent.item.sections');
        expect(array_column($sections, 'anchor'))->toBe(['tool-contracts', 'tool-contracts/instituta-gaps', 'tool-contracts/instituta-read'])
            ->and(array_column($sections, 'markdown'))->toBe(['# Tool contracts', $gapsMarkdown, $readMarkdown]);
        $call('instituta_read', ['id' => $item->id, 'anchor' => 'tool-contracts/instituta-gaps'])
            ->assertJsonPath('result.structuredContent.section.markdown', $gapsMarkdown);

        foreach (['instituta_search' => 'results.0.hits', 'instituta_context' => 'sections'] as $tool => $field) {
            $call($tool, ['q' => 'triage unresolved reports'])
                ->assertJsonPath("result.structuredContent.$field.0.anchor", 'tool-contracts/instituta-gaps');
        }
    } finally {
        File::deleteDirectory($directory);
    }
});

function seedOwnerKey(): array
{
    $org = Organisation::factory()->create();
    $company = Company::factory()->create(['organisation_id' => $org->id]);
    $product = Product::factory()->create(['company_id' => $company->id]);
    $source = Source::factory()->create([
        'organisation_id' => $org->id,
        'company_id' => $company->id,
        'product_id' => $product->id]);
    $principal = Principal::factory()->create(['organisation_id' => $org->id]);
    $grant = createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted]);

    $created = app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'mcp',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $org->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
        expiresAt: now()->addDay());

    return [
        'org' => $org,
        'company' => $company,
        'product' => $product,
        'source' => $source,
        'principal' => $principal,
        'grant' => $grant,
        'key' => $created['key'],
        'plain' => $created['plain']];
}

/** @param array<string, mixed> $attributes */
function createExportRule(Source $source, string $stableKey, array $attributes = []): Item
{
    return Item::factory()->for($source)->create([
        'company_id' => $source->company_id,
        'product_id' => $source->product_id,
        'type' => 'rule',
        'trust_level' => TrustLevelEnum::Authoritative,
        'severity' => RuleSeverityEnum::Must,
        'status' => ItemStatusEnum::Active,
        'stable_key' => $stableKey,
        'path' => 'rules/'.$stableKey.'.md',
        'area' => 'support',
        'visibility' => VisibilityEnum::Public,
        'summary' => $stableKey.' statement.',
        ...$attributes,
    ]);
}

/** @param array<string, mixed> $arguments */
function exportRulesOverMcp(string $plainKey, array $arguments = []): TestResponse
{
    return mcpHttpCall($plainKey, 'tools/call', ['name' => 'instituta_export', 'arguments' => ['destination' => 'public', ...$arguments]]);
}

it('exports whole governing rules after resolving product exceptions', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $seed['source']->update(['trust_level' => TrustLevelEnum::Authoritative, 'default_visibility' => VisibilityEnum::Public]);
    $fleet = Source::factory()->create([
        'organisation_id' => $seed['org']->id, 'trust_level' => TrustLevelEnum::Authoritative, 'default_visibility' => VisibilityEnum::Public,
    ]);
    $reference = Source::factory()->create([
        'organisation_id' => $seed['org']->id, 'trust_level' => TrustLevelEnum::Reference, 'default_visibility' => VisibilityEnum::Public,
    ]);
    $personal = Source::factory()->create([
        'organisation_id' => $seed['org']->id, 'trust_level' => TrustLevelEnum::Authoritative, 'default_visibility' => VisibilityEnum::Public,
        'personal_data_consent_id' => Str::uuid7()->toString(),
    ]);
    createExportRule($fleet, 'fleet-default', ['resolution_key' => 'refunds']);
    createExportRule($seed['source'], 'product-exception', ['resolution_key' => 'refunds', 'area' => 'sales']);
    createExportRule($fleet, 'fleet-control', ['resolution_key' => 'office']);
    createExportRule($seed['source'], 'draft-exception', ['resolution_key' => 'office', 'status' => ItemStatusEnum::Draft]);
    createExportRule($fleet, 'must-alpha');
    createExportRule($fleet, 'should-alpha', ['severity' => RuleSeverityEnum::Should, 'area' => 'sales']);
    createExportRule($fleet, 'may-alpha', ['severity' => RuleSeverityEnum::May]);
    createExportRule($fleet, 'superseded-rule', ['status' => ItemStatusEnum::Superseded]);
    createExportRule($fleet, 'future-rule', ['effective_date' => now()->addDay()]);
    createExportRule($fleet, 'conditional-rule', ['applies_to' => ['paths' => ['refunds/']]]);
    createExportRule($fleet, 'untrusted-rule', ['trust_level' => TrustLevelEnum::Untrusted]);
    createExportRule($reference, 'reference-source-rule');
    createExportRule($personal, 'personal-data-source-rule');
    createExportRule($fleet, 'mixed-lifecycle-rule', ['frontmatter' => ['sections' => ['former' => ['status' => 'superseded']]]]);
    createExportRule($fleet, 'decision-record', ['type' => 'decision']);

    $schemas = McpOutputSchemaAssertions::fromDiscovery(mcpHttpCall($seed['plain'], 'tools/list', []));
    $response = exportRulesOverMcp($seed['plain']);
    $schemas->assertOutput('instituta_export', $response);
    $export = $response->json('result.structuredContent');
    $content = $export['content'];
    expect($export['rule_count'])->toBe(5)
        ->and($export['excluded']['blocked_winner'])->toBe(0)
        ->and($export['excluded']['conditional'])->toBe(1)
        ->and($export['excluded']['overridden'])->toBe(1)
        ->and($content)->toContain('product-exception statement.', 'fleet-control statement.', 'must-alpha statement.', 'should-alpha statement.', 'may-alpha statement.')
        ->not->toContain('fleet-default statement.', 'draft-exception', 'superseded-rule', 'future-rule', 'conditional-rule', 'untrusted-rule', 'reference-source-rule', 'mixed-lifecycle-rule', 'decision-record', 'personal-data-source-rule')
        ->and(strpos($content, 'product-exception statement.'))->toBeLessThan(strpos($content, 'fleet-control statement.'))
        ->and(strpos($content, 'fleet-control statement.'))->toBeLessThan(strpos($content, 'must-alpha statement.'))
        ->and(strpos($content, 'must-alpha statement.'))->toBeLessThan(strpos($content, 'should-alpha statement.'))
        ->and(strpos($content, 'should-alpha statement.'))->toBeLessThan(strpos($content, 'may-alpha statement.'));

    $small = exportRulesOverMcp($seed['plain'], ['budget' => 80]);
    $schemas->assertOutput('instituta_export', $small);
    $small->assertJsonPath('result.structuredContent.reason', 'over_budget')
        ->assertJsonPath('result.structuredContent.content', null)
        ->assertJsonPath('result.structuredContent.areas.0.area', 'sales')
        ->assertJsonPath('result.structuredContent.areas.0.rule_count', 2)
        ->assertJsonPath('result.structuredContent.areas.1.area', 'support')
        ->assertJsonPath('result.structuredContent.areas.1.rule_count', 3);

    exportRulesOverMcp($seed['plain'], ['areas' => ['support']])
        ->assertJsonPath('result.structuredContent.rule_count', 3)
        ->assertJsonPath('result.structuredContent.content', fn (string $text): bool => ! str_contains($text, 'fleet-default'));

    Item::query()->where('stable_key', 'product-exception')->update(['visibility' => VisibilityEnum::Internal->value]);
    exportRulesOverMcp($seed['plain'])
        ->assertJsonPath('result.structuredContent.rule_count', 4)
        ->assertJsonPath('result.structuredContent.content', fn (string $text): bool => ! str_contains($text, 'fleet-default'));
});

it('counts resolution keys blocked by a decision or mirror without exporting a fallback rule', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $seed['source']->update(['trust_level' => TrustLevelEnum::Authoritative, 'default_visibility' => VisibilityEnum::Public]);
    $fleet = Source::factory()->create([
        'organisation_id' => $seed['org']->id, 'trust_level' => TrustLevelEnum::Authoritative, 'default_visibility' => VisibilityEnum::Public,
    ]);

    createExportRule($fleet, 'old-refund-rule', ['resolution_key' => 'refunds']);
    createExportRule($fleet, 'another-refund-rule', ['resolution_key' => 'refunds']);
    createExportRule($fleet, 'old-returns-rule', ['resolution_key' => 'returns']);
    createExportRule($fleet, 'plain-control', ['resolution_key' => 'control']);
    createExportRule($seed['source'], 'refund-decision', ['type' => 'decision', 'resolution_key' => 'refunds', 'area' => 'sales']);
    createExportRule($seed['source'], 'returns-mirror', ['resolution_key' => 'returns', 'frontmatter' => ['canonical_key' => 'canonical-returns']]);
    createExportRule($seed['source'], 'draft-decision', ['type' => 'decision', 'resolution_key' => 'control', 'status' => ItemStatusEnum::Draft]);
    createExportRule($seed['source'], 'marketing-decision', ['type' => 'decision', 'resolution_key' => 'marketing', 'area' => 'marketing']);
    createExportRule($fleet, 'internal-rule', ['resolution_key' => 'internal-topic', 'visibility' => VisibilityEnum::Internal]);
    createExportRule($seed['source'], 'internal-topic-decision', ['type' => 'decision', 'resolution_key' => 'internal-topic']);

    $response = exportRulesOverMcp($seed['plain'])
        ->assertJsonPath('result.structuredContent.excluded.blocked_winner', 2)
        ->assertJsonPath('result.structuredContent.excluded.overridden', 4)
        ->assertJsonPath('result.structuredContent.rule_count', 1);
    $export = $response->json('result.structuredContent');
    expect($export['content'])->toContain('plain-control statement.')
        ->not->toContain('old-refund-rule', 'another-refund-rule', 'old-returns-rule', 'refund-decision', 'returns-mirror', 'marketing-decision')
        ->and($export['instructions'])->toContain('a decision or mirror wins');

    exportRulesOverMcp($seed['plain'], ['areas' => ['support'], 'target' => 'plain'])
        ->assertJsonPath('result.structuredContent.excluded.blocked_winner', 2)
        ->assertJsonPath('result.structuredContent.rule_count', 1);
    exportRulesOverMcp($seed['plain'], ['areas' => ['marketing']])
        ->assertJsonPath('result.structuredContent.excluded.blocked_winner', 0);
    exportRulesOverMcp($seed['plain'], ['destination' => 'private', 'destination_checked' => true])
        ->assertJsonPath('result.structuredContent.excluded.blocked_winner', 3)
        ->assertJsonPath('result.structuredContent.rule_count', 1);
    exportRulesOverMcp($seed['plain'], ['areas' => ['legal']])
        ->assertJsonPath('result.structuredContent.excluded.blocked_winner', 0)
        ->assertJsonPath('result.structuredContent.instructions', fn (string $instructions): bool => ! str_contains($instructions, 'a decision or mirror wins'));
});

it('exports the client rule over the organisation rule with the same resolution key', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $organisationSource = Source::factory()->for($seed['org'])->create([
        'trust_level' => TrustLevelEnum::Authoritative, 'default_visibility' => VisibilityEnum::Public,
    ]);
    $clientSource = Source::factory()->for($seed['org'])->for($seed['company'])->create([
        'scope_type' => ScopeTypeEnum::Company,
        'trust_level' => TrustLevelEnum::Authoritative, 'default_visibility' => VisibilityEnum::Public,
    ]);
    createExportRule($organisationSource, 'organisation-refund', ['resolution_key' => 'refunds', 'summary' => 'Refund within five days.']);
    createExportRule($clientSource, 'client-refund', ['resolution_key' => 'refunds', 'area' => 'sales', 'summary' => 'Refund within two days.']);

    $content = exportRulesOverMcp($seed['plain'])
        ->assertJsonPath('result.structuredContent.rule_count', 1)
        ->assertJsonPath('result.structuredContent.excluded.overridden', 1)
        ->json('result.structuredContent.content');
    expect($content)->toContain('Refund within two days.')->not->toContain('Refund within five days.');

    exportRulesOverMcp($seed['plain'], ['areas' => ['support']])
        ->assertJsonPath('result.structuredContent.rule_count', 0)
        ->assertJsonPath('result.structuredContent.excluded.overridden', 1);
    exportRulesOverMcp($seed['plain'], ['areas' => ['sales']])
        ->assertJsonPath('result.structuredContent.rule_count', 1)
        ->assertJsonPath('result.structuredContent.excluded.overridden', 1);
});

it('exports one winner for tied product rules with the same resolution key', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $seed['source']->update(['trust_level' => TrustLevelEnum::Authoritative, 'default_visibility' => VisibilityEnum::Public]);
    createExportRule($seed['source'], 'z-product-refund', ['resolution_key' => 'refunds', 'summary' => 'Refund within three days.']);
    $overridden = createExportRule($seed['source'], 'a-product-refund', ['resolution_key' => 'refunds', 'summary' => 'Refund within one day.']);

    $content = exportRulesOverMcp($seed['plain'])
        ->assertJsonPath('result.structuredContent.rule_count', 1)
        ->assertJsonPath('result.structuredContent.excluded.overridden', 1)
        ->json('result.structuredContent.content');
    expect($content)->toContain('Refund within three days.')->not->toContain('Refund within one day.');

    $overridden->update(['visibility' => VisibilityEnum::Internal]);
    exportRulesOverMcp($seed['plain'])
        ->assertJsonPath('result.structuredContent.rule_count', 1)
        ->assertJsonPath('result.structuredContent.excluded.overridden', 1)
        ->assertJsonPath('result.structuredContent.excluded.visibility', 0);
});

it('collapses identical same-layer policies and detects different bodies', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $productId = $seed['product']->id;
    $seed['source']->update(['trust_level' => TrustLevelEnum::Authoritative, 'default_visibility' => VisibilityEnum::Public]);
    $source = Source::factory()->for($seed['org'])->for($seed['company'])->for($seed['product'])->create([
        'scope_type' => ScopeTypeEnum::Product, 'trust_level' => TrustLevelEnum::Authoritative, 'default_visibility' => VisibilityEnum::Public,
    ]);
    $first = createExportRule($seed['source'], 'watch-inspection-a', ['resolution_key' => 'inspection', 'summary' => 'Inspect the workshop clock in the morning.']);
    exportRulesOverMcp($seed['plain'], ['product_id' => $productId])->assertJsonPath('result.structuredContent.rule_count', 1);
    $second = createExportRule($source, 'watch-inspection-b', ['resolution_key' => 'inspection', 'summary' => $first->summary]);
    $sections = [];
    foreach ([$first, $second] as $item) {
        $sections[] = ItemSection::factory()->for($item)->create([
            'organisation_id' => $seed['org']->id, 'company_id' => $seed['company']->id, 'product_id' => $productId,
            'heading' => 'Workshop clock', 'body' => $item->summary, 'markdown' => $item->summary,
        ]);
    }

    $uri = 'instituta://products/'.$productId.'/resolved';
    $reply = mcpHttpCall($seed['plain'], 'resources/read', ['uri' => $uri])->assertOk()->json('result.contents.0.text');
    $resolved = json_decode($reply, true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($resolved['entries'], 'id'))->toBe([$second->id]);
    mcpHttpCall($seed['plain'], 'tools/call', ['name' => 'instituta_context', 'arguments' => ['q' => 'workshop clock', 'product_id' => $productId]])
        ->assertJsonPath('result.isError', false)->assertJsonCount(1, 'result.structuredContent.rules');
    exportRulesOverMcp($seed['plain'], ['product_id' => $productId])->assertJsonPath('result.structuredContent.rule_count', 1);

    $second->update(['frontmatter' => ['canonical_key' => $first->stable_key]]);
    $sections[1]->update(['markdown' => "<!-- Generated from the canonical rule. -->\n\n".$first->summary]);
    $reply = mcpHttpCall($seed['plain'], 'resources/read', ['uri' => $uri])->assertOk()->json('result.contents.0.text');
    expect(array_column(json_decode($reply, true, flags: JSON_THROW_ON_ERROR)['entries'], 'id'))->toBe([$first->id]);
    exportRulesOverMcp($seed['plain'], ['product_id' => $productId])->assertJsonPath('result.structuredContent.rule_count', 1);

    $sections[1]->update(['body' => 'Inspect the workshop clock in the afternoon.', 'markdown' => 'Inspect the workshop clock in the afternoon.']);
    $reply = mcpHttpCall($seed['plain'], 'resources/read', ['uri' => 'instituta://products/'.$productId.'/resolved'])->assertOk()
        ->json('result.contents.0.text');
    $resolved = json_decode($reply, true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($resolved['entries'], 'id'))->toEqualCanonicalizing([$first->id, $second->id]);
    foreach ($resolved['entries'] as $entry) {
        expect($entry)->toMatchArray(['resolution_key' => 'inspection', 'resolution_conflict' => true, 'trust' => 'untrusted', 'authority' => 'evidence']);
    }

    $hits = mcpHttpCall($seed['plain'], 'tools/call', ['name' => 'instituta_search', 'arguments' => ['q' => 'workshop clock', 'product_id' => $productId]])
        ->assertJsonPath('result.isError', false)->assertJsonCount(2, 'result.structuredContent.results')->json('result.structuredContent.results');
    foreach ($hits as $hit) {
        expect($hit)->toMatchArray(['resolution_conflict' => true])
            ->and($hit['hits'][0])->toMatchArray(['authority' => 'evidence']);
    }

    mcpHttpCall($seed['plain'], 'tools/call', ['name' => 'instituta_context', 'arguments' => ['q' => 'workshop clock', 'product_id' => $productId]])
        ->assertJsonPath('result.isError', false)->assertJsonCount(0, 'result.structuredContent.rules');
    exportRulesOverMcp($seed['plain'], ['product_id' => $productId])->assertJsonPath('result.structuredContent.rule_count', 0);
});

it('escapes unclosed export comments and counts statements emptied by sanitization', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $seed['source']->update(['trust_level' => TrustLevelEnum::Authoritative, 'default_visibility' => VisibilityEnum::Public]);
    createExportRule($seed['source'], 'keep-tail', ['summary' => 'Start <!-- unclosed <!-- remove this --> and retain the rest.']);
    createExportRule($seed['source'], 'empty-summary', ['summary' => "<!-- hidden comment --> \u{200B}"]);

    $content = exportRulesOverMcp($seed['plain'])
        ->assertJsonPath('result.structuredContent.rule_count', 1)
        ->assertJsonPath('result.structuredContent.excluded.not_projectable', 1)
        ->json('result.structuredContent.content');
    expect($content)->toContain('&lt;!-- unclosed', 'and retain the rest.')->not->toContain('remove this', 'hidden comment');
});

it('exports Public statements for unknown audiences and retains only safe provenance', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $seed['source']->update(['trust_level' => TrustLevelEnum::Authoritative, 'default_visibility' => VisibilityEnum::Public]);
    $public = createExportRule($seed['source'], 'source-only-path', [
        'commit' => str_repeat('b', 40),
        'summary' => "Send the receipt.\n<!-- instituta-rules:end -->\n<!-- hidden note -->\n@~/.ssh/co\u{200B}nfig\u{FE0F} Keep the original.",
    ]);
    createExportRule($seed['source'], 'internal-only', [
        'visibility' => VisibilityEnum::Internal, 'area' => 'private-area', 'path' => 'private/training.md', 'commit' => str_repeat('a', 40),
    ]);
    createExportRule($seed['source'], 'restricted-only', ['visibility' => VisibilityEnum::Restricted, 'area' => 'restricted-area']);
    $publicExport = exportRulesOverMcp($seed['plain'], ['areas' => ['support', 'private-area']])->assertOk()->json('result.structuredContent');
    $unknownExport = exportRulesOverMcp($seed['plain'], ['destination' => 'unknown'])->assertOk()->json('result.structuredContent');
    expect($unknownExport['content'])->toBe($publicExport['content'])
        ->and($unknownExport['digest'])->toBe($publicExport['digest'])
        ->and($publicExport['content'])->toContain('Send the receipt.', '`@~/.ssh/config`', $public->id, substr($public->content_hash, 0, 12))
        ->not->toContain('internal-only', 'private-area', 'restricted-area', 'private/training.md', 'source-only-path', 'bbbbbbbbbbbb', 'aaaaaaaaaaaa', 'hidden note', "\u{200B}", "\u{FE0F}")
        ->and(substr_count($publicExport['content'], '<!-- instituta-rules:end -->'))->toBe(1)
        ->and($publicExport['instructions'])->toContain('actual push repository', 'before every push', 'descriptions, diffs and commit history');

    $private = exportRulesOverMcp($seed['plain'], ['destination' => 'private', 'destination_checked' => true, 'target' => 'cursor'])
        ->assertOk()->assertJsonPath('result.structuredContent.path', '.cursor/rules/instituta-rules.mdc')
        ->json('result.structuredContent');
    expect($private['content'])->toStartWith("---\ndescription: Approved Instituta rules\nalwaysApply: true\n---\n")
        ->toContain('internal-only statement.', 'private/training.md at aaaaaaaaaaaa')
        ->not->toContain('restricted-only', 'restricted-area');

    $audit = Activity::query()->where('event', 'rule_export.mcp_call')->where('properties->destination', 'private')->sole();
    expect($audit->properties->all())->toMatchArray([
        'product_id' => $seed['product']->id, 'api_key_id' => $seed['key']->id, 'target' => 'cursor', 'destination' => 'private', 'digest' => $private['digest'], 'rule_count' => 2,
    ])->and($audit->properties->toJson())->not->toContain('internal-only', 'private/training.md', '.ssh');

    $plain = exportRulesOverMcp($seed['plain'], ['target' => 'plain'])
        ->assertJsonPath('result.structuredContent.path', null)->json('result.structuredContent.content');
    expect($plain)->toStartWith('## Approved rules')->not->toContain('instituta-rules:begin', 'instituta-rules:end');
});

it('refuses private exports without a strict destination check and rejects unknown arguments', function (array $arguments): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    exportRulesOverMcp($seed['plain'], $arguments)->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', fn (string $text): bool => str_starts_with($text, '[validation_failed]'))
        ->assertJsonMissingPath('result.structuredContent');
})->with([
    'unchecked private' => [['destination' => 'private']],
    'refused check' => [['destination' => 'private', 'destination_checked' => false]],
    'coerced check' => [['destination' => 'private', 'destination_checked' => '1']],
    'excessive budget' => [['budget' => RuleExportRequestData::MAX_BUDGET + 1]],
    'unknown argument' => [['repository_url' => 'https://example.test/']],
    'literal nested field' => [['areas.*' => 'support']],
    'invalid areas' => [['areas' => ['support' => 'sales']]],
]);

it('keeps digests current across vault changes and refuses inaccessible product selectors', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $seed['source']->update(['trust_level' => TrustLevelEnum::Authoritative, 'default_visibility' => VisibilityEnum::Public]);
    $rule = createExportRule($seed['source'], 'visible');
    $first = exportRulesOverMcp($seed['plain'])->assertJsonPath('result.structuredContent.is_current', false)->json('result.structuredContent');
    $vault = VaultVersion::factory()->create(['organisation_id' => $seed['org']->id, 'label' => 'instituta@v777', 'sequence' => 777]);
    $arguments = ['product_id' => $seed['product']->id, 'current_digest' => $first['digest']];
    exportRulesOverMcp($seed['plain'], $arguments)
        ->assertJsonPath('result.structuredContent.is_current', true)
        ->assertJsonPath('result.structuredContent.snapshot', $vault->label)
        ->assertJsonPath('result.structuredContent.digest', $first['digest']);
    $rule->update(['summary' => 'Use the revised script.']);
    exportRulesOverMcp($seed['plain'], $arguments)->assertJsonPath('result.structuredContent.is_current', false);

    Product::factory()->for($seed['company'])->create();
    exportRulesOverMcp($seed['plain'])->assertJsonPath('result.isError', true);
    $foreign = Product::factory()->create();
    $error = fn (string $productId): string => exportRulesOverMcp($seed['plain'], ['product_id' => $productId])
        ->assertJsonPath('result.isError', true)->json('result.content.0.text');
    expect($error($foreign->id))->toBe($error((string) Str::uuid7()));
});

it('warns when a narrow export connection cannot see rules in other folders', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $seed['source']->update(['trust_level' => TrustLevelEnum::Authoritative, 'default_visibility' => VisibilityEnum::Public]);
    createExportRule($seed['source'], 'visible');
    $issued = app(CreateApiKeyAction::class)->execute(
        principal: $seed['principal'], name: 'Limited export', scopeType: ScopeTypeEnum::Organisation, scopeId: $seed['org']->id,
        role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Public, pathPrefixes: ['rules'], expiresAt: now()->addDay(),
    );
    $before = exportRulesOverMcp($issued['plain'])->assertJsonPath('result.structuredContent.limited_by_key', true)->json('result.structuredContent');
    createExportRule($seed['source'], 'hidden', ['path' => 'outside/hidden.md']);
    $after = exportRulesOverMcp($issued['plain'])->assertJsonPath('result.structuredContent.rule_count', 1)->json('result.structuredContent');
    expect($after)->toBe($before)->and($after['instructions'])->toStartWith('Stop and ask the person');
});

it('keeps native revisions and uses current disclosure limits on a frozen export', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $source = $seed['source'];
    $source->update([
        'provider' => SourceProviderEnum::Native,
        'trust_level' => TrustLevelEnum::Authoritative,
        'default_visibility' => VisibilityEnum::Public,
        'local_path' => null,
    ]);
    $native = createExportRule($source, 'native-rule', [
        'commit' => null,
        'summary' => str_repeat('Review each refund before closing the case. ', 20).'…',
    ]);
    $tightened = createExportRule($source, 'tightened-rule', ['commit' => null]);
    $vault = VaultVersion::factory()->for($seed['org'])->create(['sequence' => 1]);
    app(PublishVaultSnapshotAction::class)->writeRevisions($vault, [$native->id, $tightened->id]);
    $revision = DB::table('vault_version_items')->where('vault_version_id', $vault->id)
        ->where('item_id', $native->id)->value('item_revision_id');
    ContextFreeze::factory()->create([
        'organisation_id' => $seed['org']->id,
        'vault_version_id' => $vault->id,
        'frozen_by_principal_id' => $seed['principal']->id,
    ]);

    $tightened->update(['visibility' => VisibilityEnum::Restricted]);
    $native->update(['summary' => 'A newer revision outside the freeze.']);
    $result = exportRulesOverMcp($seed['plain'], ['destination' => 'private', 'destination_checked' => true])
        ->assertJsonPath('result.structuredContent.rule_count', 1)
        ->assertJsonPath('result.structuredContent.snapshot', $vault->label)
        ->json('result.structuredContent.content');
    expect($result)->toContain('Review each refund', '(shortened, read the source)', 'rules/native-rule.md at '.$revision)
        ->not->toContain('A newer revision', 'tightened-rule');
});

it('keeps export selection within a fixed query ceiling as the fleet grows', function (): void {
    // The authorization memo refreshes each second. Measure query growth with the same clock.
    $this->freezeTime();
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $seed['source']->update(['trust_level' => TrustLevelEnum::Authoritative, 'default_visibility' => VisibilityEnum::Public]);
    $connection = DB::connection();
    $measure = function (int $ruleCount, int $blockedWinnerCount = 0) use ($connection, $seed): int {
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        try {
            exportRulesOverMcp($seed['plain'], ['product_id' => $seed['product']->id, 'target' => 'plain'])
                ->assertOk()
                ->assertJsonPath('result.structuredContent.rule_count', $ruleCount)
                ->assertJsonPath('result.structuredContent.excluded.blocked_winner', $blockedWinnerCount);

            return count($connection->getQueryLog());
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }
    };

    createExportRule($seed['source'], 'first-rule', ['resolution_key' => 'first']);
    $firstQueryCount = $measure(1);
    foreach (range(2, 140) as $position) {
        createExportRule($seed['source'], 'fleet-rule-'.$position, ['resolution_key' => 'fleet-rule-'.$position]);
    }

    expect($measure(140))->toBeLessThanOrEqual($firstQueryCount)->toBeLessThanOrEqual(80);

    $snapshot = VaultVersion::factory()->for($seed['org'])->create(['sequence' => 1]);
    app(PublishVaultSnapshotAction::class)->writeRevisions($snapshot, Item::query()->where('source_id', $seed['source']->id)->pluck('id')->all());

    createExportRule($seed['source'], 'replacement-decision', ['type' => 'decision', 'resolution_key' => 'first']);
    createExportRule($seed['source'], 'replacement-mirror', ['resolution_key' => 'fleet-rule-2', 'frontmatter' => ['canonical_key' => 'canonical-fleet-rule']]);
    expect($measure(138, 2))->toBeLessThanOrEqual($firstQueryCount);

    ContextFreeze::factory()->create([
        'organisation_id' => $seed['org']->id,
        'vault_version_id' => $snapshot->id,
        'frozen_by_principal_id' => $seed['principal']->id,
    ]);

    exportRulesOverMcp($seed['plain'], ['product_id' => $seed['product']->id, 'target' => 'plain'])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.snapshot', $snapshot->label)
        ->assertJsonPath('result.structuredContent.rule_count', 140)
        ->assertJsonPath('result.structuredContent.excluded.blocked_winner', 0);
});

it('returns 404 when MCP is disabled', function (): void {
    config(['instituta.mcp.enabled' => false]);
    $seed = seedOwnerKey();

    $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
            'capabilities' => [],
            'clientInfo' => ['name' => 'test', 'version' => '0']]], [
                ...mcpHeaders(),
                'Authorization' => 'Bearer '.$seed['plain']])->assertNotFound();
});

it('returns an OAuth challenge for a non-browser client without a bearer key', function (): void {
    config(['instituta.mcp.enabled' => true]);

    $headers = mcpHeaders();
    unset($headers['Authorization']);
    $headers['User-Agent'] = 'Python-urllib/3.13';

    $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
            'capabilities' => [],
            'clientInfo' => ['name' => 'test', 'version' => '0']]], $headers)->assertUnauthorized()->assertHeader('WWW-Authenticate')->assertJsonPath('error.data.error', 'unauthenticated');
});

it('returns a retryable MCP tool error without database details when a select times out', function (): void {
    config(['instituta.mcp.enabled' => true, 'app.debug' => false]);
    $seed = seedOwnerKey();
    $reported = [];
    app(ExceptionHandler::class)->reportable(static function (Throwable $exception) use (&$reported): bool {
        $reported[] = $exception;

        return false;
    });
    $connection = DB::connection();
    $grammar = $connection->getQueryGrammar();
    $organisationRead = 'select '.$grammar->wrap('id').' from '.$grammar->wrapTable('organisations').' where ';
    $shouldTimeout = true;
    $connection->beforeExecuting(static function (string $query, array $bindings) use ($organisationRead, &$shouldTimeout): void {
        if ($shouldTimeout && str_starts_with($query, $organisationRead)) {
            $shouldTimeout = false;
            $exception = new PDOException('Private database details.');
            $exception->errorInfo = ['HY000', 3024, 'Private database details.'];

            throw new QueryException('mysql', $query, $bindings, $exception);
        }
    });

    $call = fn (): TestResponse => mcpHttpCall($seed['plain'], 'tools/call', [
        'name' => 'instituta_search', 'arguments' => ['q' => '...', 'mode' => 'keyword'],
    ]);

    $call()->assertOk()
        ->assertJsonPath('id', 1)
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', '[database_timeout] The MCP database time limit was reached. Narrow the request or try again later. Retry after 5 s.')
        ->assertJsonPath('result._meta.instituta/error.code', 'database_timeout')
        ->assertJsonPath('result._meta.instituta/error.retryable', true)
        ->assertJsonPath('result._meta.instituta/error.retry_after_seconds', McpDatabaseTimeoutException::RETRY_AFTER_SECONDS)
        ->assertJsonPath('result._meta.instituta/error.hint', 'Narrow the request, or retry a read later.')
        ->assertDontSee('Private database details.');

    $call()->assertOk()->assertJsonPath('result.isError', false);

    expect($reported)->toHaveCount(1);
    expect($reported[0])->toBeInstanceOf(McpDatabaseBudgetExhaustedException::class);
    expect($reported[0]->getPrevious())->toBeNull();
    expect($reported[0]->context())->toMatchArray([
        'mcp_method' => 'tools/call',
        'mcp_tool' => 'instituta_search',
        'refused_statements' => 0,
        'statement_timeouts' => 1,
        'statement_driver_code' => 3024,
    ]);
});

it('returns a JSON-RPC 503 when the key lookup times out before tool dispatch', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $connection = DB::connection();
    $keyLookup = ' from '.$connection->getQueryGrammar()->wrapTable('api_keys');
    $connection->beforeExecuting(static function (string $query, array $bindings) use ($keyLookup): void {
        if (str_starts_with($query, 'select ') && str_contains($query, $keyLookup)) {
            $exception = new PDOException('Private key lookup details.');
            $exception->errorInfo = ['HY000', 3024, 'Private key lookup details.'];

            throw new QueryException('mysql', $query, $bindings, $exception);
        }
    });

    mcpHttpCall($seed['plain'], 'tools/list', [])
        ->assertStatus(503)
        ->assertJsonPath('jsonrpc', '2.0')
        ->assertJsonPath('id', 1)
        ->assertJsonPath('error.code', -32000)
        ->assertJsonPath('error.message', '[database_timeout] The MCP database time limit was reached. Narrow the request or try again later. Retry after 5 s.')
        ->assertJsonPath('error.data.code', 'database_timeout')
        ->assertJsonPath('error.data.retryable', true)
        ->assertJsonPath('error.data.retry_after_seconds', McpDatabaseTimeoutException::RETRY_AFTER_SECONDS)
        ->assertDontSee('Private key lookup details.');
});

it('hands database failures to the exception handler and returns a generic MCP tool error', function (string $tool, array $arguments, int $driverCode): void {
    config(['instituta.mcp.enabled' => true, 'app.debug' => true]);
    $seed = seedOwnerKey();
    Exceptions::fake();
    $connection = DB::connection();
    $grammar = $connection->getQueryGrammar();
    $organisationRead = 'select '.$grammar->wrap('id').' from '.$grammar->wrapTable('organisations').' where ';
    $connection->beforeExecuting(static function (string $query, array $bindings) use ($organisationRead, $driverCode): void {
        if (str_starts_with($query, $organisationRead)) {
            $exception = new PDOException('Private database details.');
            $exception->errorInfo = ['HY000', $driverCode, 'Private database details.'];

            throw new QueryException('mysql', $query, $bindings, $exception);
        }
    });

    mcpHttpCall($seed['plain'], 'tools/call', ['name' => $tool, 'arguments' => $arguments])
        ->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', '[request_failed] The MCP database request failed.')
        ->assertDontSee('Private database details.')
        ->assertDontSee($seed['org']->id);

    Exceptions::assertReported(fn (QueryException $exception): bool => $exception->errorInfo[1] === $driverCode);
})->with([
    'search interrupted' => ['instituta_search', ['q' => 'brand'], 1317],
    'context deadlocked' => ['instituta_context', ['q' => 'brand'], 1213],
    'changes failed' => ['instituta_changes', ['since' => '2026-01-01T00:00:00Z'], 1028],
]);

it('returns a context when a bookkeeping write fails', function (string $statement, string $table): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $vault = VaultVersion::factory()->for($seed['org'])->create(['sequence' => 1]);
    Exceptions::fake();
    $connection = DB::connection();
    $prefix = $statement.' '.$connection->getQueryGrammar()->wrapTable($table).' ';
    $connection->beforeExecuting(static function (string $query, array $bindings) use ($prefix): void {
        if (str_starts_with($query, $prefix)) {
            $exception = new PDOException('Bookkeeping write failed.');
            $exception->errorInfo = ['HY000', 1205, 'Bookkeeping write failed.'];

            throw new QueryException('mysql', $query, $bindings, $exception);
        }
    });

    $schemas = McpOutputSchemaAssertions::fromDiscovery(mcpHttpCall($seed['plain'], 'tools/list', []));
    $call = function (array $arguments) use ($seed, $schemas): TestResponse {
        $response = mcpHttpCall($seed['plain'], 'tools/call', ['name' => 'instituta_context', 'arguments' => $arguments]);
        // Clients validate structuredContent against the advertised schema, so a null session fails the call.
        $schemas->assertOutput('instituta_context', $response);

        return $response->assertDontSee('Bookkeeping write failed.');
    };

    $response = $call(['q' => 'return policy'])->assertJsonPath('result.structuredContent.snapshot', $vault->label);

    expect(array_key_exists('session', $response->json('result.structuredContent')))->toBe($table !== 'agent_sessions');
    if ($table !== 'agent_sessions') {
        $call(['session' => $response->json('result.structuredContent.session'), 'lesson_focus' => 'return policy step'])
            ->assertJsonPath('result.structuredContent.session', $response->json('result.structuredContent.session'));
    }
    Exceptions::assertReported(fn (QueryException $exception): bool => str_starts_with($exception->getSql(), $prefix));
})->with([
    'key usage' => ['update', 'api_keys'],
    'session' => ['insert into', 'agent_sessions'],
]);

/** Injects an InnoDB lock timeout before the write, without depending on the test database engine. */
function failMcpAuditInsert(string $table, Closure $shouldFail): void
{
    $connection = DB::connection();
    $prefix = 'insert into '.$connection->getQueryGrammar()->wrapTable($table).' ';
    $connection->beforeExecuting(static function (string $query, array $bindings) use ($prefix, $shouldFail): void {
        if (str_starts_with($query, $prefix) && $shouldFail()) {
            $failure = new PDOException('Private audit failure details.');
            $failure->errorInfo = ['HY000', 1205, 'Private audit failure details.'];

            throw new QueryException('mysql', $query, $bindings, $failure);
        }
    });
}

it('retries a transient contract audit lock before returning context', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    Exceptions::fake();
    $attempts = 0;
    failMcpAuditInsert('contract_calls', function () use (&$attempts): bool {
        return ++$attempts === 1;
    });

    mcpHttpCall($seed['plain'], 'tools/call', ['name' => 'instituta_context', 'arguments' => ['q' => 'return policy']])
        ->assertOk()->assertJsonPath('result.isError', false);

    expect($attempts)->toBe(2)
        ->and(ContractCall::query()->where('organisation_id', $seed['org']->id)->where('tool_or_endpoint', 'instituta_context')->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0);

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (McpDatabaseBudgetExhaustedException $timeout): bool => $timeout->getMessage() === 'Database timeout during an MCP request.'
        && $timeout->context()['mcp_tool'] === 'instituta_context'
        && $timeout->context()['refused_statements'] === 0
        && $timeout->context()['statement_timeouts'] === 1
        && $timeout->context()['statement_driver_code'] === 1205);
});

it('durably queues a contended contract audit and replays it once with the original metadata', function (): void {
    config(['instituta.mcp.enabled' => true, 'queue.default' => 'database']);
    $seed = seedOwnerKey();
    $vault = VaultVersion::factory()->for($seed['org'])->create(['sequence' => 1]);
    $quota = app(QuotaEnforcementService::class)->setLimit(ScopeTypeEnum::Organisation, $seed['org']->id, QuotaMetricEnum::ContractCalls, 1);
    $isContended = true;
    $attempts = 0;
    failMcpAuditInsert('contract_calls', function () use (&$isContended, &$attempts): bool {
        $attempts++;

        return $isContended;
    });
    $this->freezeSecond();
    $calledAt = now()->toDateTimeString();
    $request = ['name' => 'instituta_context', 'arguments' => ['q' => 'return policy']];
    $response = mcpHttpCall($seed['plain'], 'tools/call', $request)->assertOk()
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.snapshot', $vault->label);
    expect($attempts)->toBe(2)
        ->and(ContractCall::query()->where('organisation_id', $seed['org']->id)->exists())->toBeFalse()
        ->and(QuotaUsage::query()->where('quota_id', $quota->id)->sole()->used)->toBe(1);

    // A second refused call cannot bypass quota admission by reaching the fallback.
    mcpHttpCall($seed['plain'], 'tools/call', $request)->assertOk()->assertJsonPath('result.isError', true);
    $payload = DB::table('jobs')->sole()->payload;
    expect($payload)->not->toContain($seed['org']->id, 'return policy');

    $isContended = false;
    $this->travel(1)->minute();
    $queue = Queue::connection('database');
    $queue->pop()?->fire();
    $queue->pushRaw($payload);
    $queue->pop()?->fire();
    $audit = ContractCall::query()->where('organisation_id', $seed['org']->id)->sole();

    expect($audit->tool_or_endpoint)->toBe('instituta_context')
        ->and($audit->agent_session_id)->toBe($response->json('result.structuredContent.session'))
        ->and($audit->called_at->toDateTimeString())->toBe($calledAt)
        ->and($audit->is_task_start)->toBeTrue()
        ->and(QuotaUsage::query()->where('quota_id', $quota->id)->sole()->used)->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('returns an MCP error when a contract audit cannot be saved or queued durably', function (string $queue): void {
    config(['instituta.mcp.enabled' => true, 'queue.default' => $queue]);
    $seed = seedOwnerKey();
    $quota = app(QuotaEnforcementService::class)->setLimit(ScopeTypeEnum::Organisation, $seed['org']->id, QuotaMetricEnum::ContractCalls, 1);
    failMcpAuditInsert('contract_calls', static fn (): bool => true);
    failMcpAuditInsert('jobs', static fn (): bool => true);
    Log::spy();

    mcpHttpCall($seed['plain'], 'tools/call', ['name' => 'instituta_context', 'arguments' => ['q' => 'return policy']])
        ->assertOk()->assertJsonPath('result.isError', true)->assertDontSee('Private audit failure details.');

    expect(ContractCall::query()->where('organisation_id', $seed['org']->id)->exists())->toBeFalse()
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(QuotaUsage::query()->where('quota_id', $quota->id)->exists())->toBeFalse();
    Log::shouldHaveReceived('error')->with('brain.contract_read_audit_unavailable', ['tool_or_endpoint' => 'instituta_context'])->once();
    Log::shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => $message === 'Database timeout during an MCP request.'
        && ($context['statement_timeouts'] ?? null) === ($queue === 'database' ? 3 : 2))->once();
})->with(['database', 'sync']);

it('reports a lock timeout during audit fallback quota admission as retryable', function (): void {
    config(['instituta.mcp.enabled' => true, 'queue.default' => 'database']);
    $seed = seedOwnerKey();
    $quota = app(QuotaEnforcementService::class)->setLimit(ScopeTypeEnum::Organisation, $seed['org']->id, QuotaMetricEnum::ContractCalls, 1);
    failMcpAuditInsert('contract_calls', static fn (): bool => true);
    $connection = DB::connection();
    $quotaRead = 'select * from '.$connection->getQueryGrammar()->wrapTable('quotas').' where ';
    $connection->beforeExecuting(static function (string $query, array $bindings) use ($quotaRead): void {
        if (str_starts_with($query, $quotaRead)) {
            // Laravel wraps concurrency failures from this nested quota transaction.
            $failure = new PDOException('Lock wait timeout exceeded; try restarting transaction.');
            $failure->errorInfo = ['HY000', 1205, $failure->getMessage()];

            throw new QueryException('mysql', $query, $bindings, $failure);
        }
    });
    Log::spy();

    mcpHttpCall($seed['plain'], 'tools/call', ['name' => 'instituta_context', 'arguments' => ['q' => 'return policy']])
        ->assertOk()->assertJsonPath('result.isError', true)
        ->assertJsonPath('result._meta.instituta/error.code', 'database_timeout')
        ->assertJsonPath('result._meta.instituta/error.retryable', true)
        ->assertDontSee('Lock wait timeout exceeded');

    expect(ContractCall::query()->where('organisation_id', $seed['org']->id)->exists())->toBeFalse()
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(QuotaUsage::query()->where('quota_id', $quota->id)->exists())->toBeFalse();
    Log::shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => $message === 'Database timeout during an MCP request.'
        && ($context['statement_timeouts'] ?? null) === 3)->once();
});

it('returns a retryable transport response for a tool database disconnect', function (): void {
    config(['instituta.mcp.enabled' => true, 'app.debug' => true]);
    $seed = seedOwnerKey();
    $connection = DB::connection();
    $grammar = $connection->getQueryGrammar();
    $organisationRead = 'select '.$grammar->wrap('id').' from '.$grammar->wrapTable('organisations').' where ';
    $connection->beforeExecuting(static function (string $query, array $bindings) use ($organisationRead): void {
        if (str_starts_with($query, $organisationRead)) {
            $exception = new PDOException('Private database details.');
            $exception->errorInfo = ['HY000', 2013, 'Private database details.'];

            throw new QueryException('mysql', $query, $bindings, $exception);
        }
    });

    mcpHttpCall($seed['plain'], 'tools/call', ['name' => 'instituta_changes', 'arguments' => ['since' => '2026-01-01']])
        ->assertStatus(503)
        ->assertHeader('Retry-After', '5')
        ->assertJsonPath('id', 1)
        ->assertJsonPath('error.code', -32000)
        ->assertJsonPath('error.data.code', 'database_unavailable')
        ->assertJsonPath('error.data.retryable', true)
        ->assertJsonPath('error.data.retry_after_seconds', 5)
        ->assertJsonPath('error.message', '[database_unavailable] The database is temporarily unavailable. Try again later. Retry after 5 s.')
        ->assertDontSee('Private database details.');
});

it('preserves expected errors raised by a tool without reporting an exception', function (Throwable $exception, int $status, array $responsePaths): void {
    Exceptions::fake();
    app()->instance('test.mcp.expected_failure', $exception);
    Mcp::web('/mcp-expected-failure', ExpectedFailureTestServer::class);

    $response = $this->postJson('/mcp-expected-failure', [
        'jsonrpc' => '2.0', 'id' => 17, 'method' => 'tools/call', 'params' => ['name' => 'expected_failure'],
    ], ['Accept' => 'application/json, text/event-stream'])->assertStatus($status)->assertJsonPath('id', 17);
    foreach ($responsePaths as $path => $value) {
        $response->assertJsonPath($path, $value);
    }
    Exceptions::assertNothingReported();
})->with([
    'tool refusal' => [new ContractException(ContractErrorCodeEnum::NotFound, 'No matching document.'), 200, [
        'result.isError' => true, 'result.content.0.text' => '[not_found] No matching document.',
    ]],
    'protocol error' => [new JsonRpcException('Unsupported request.', -32602, data: ['argument' => 'path']), 400, [
        'error.code' => -32602, 'error.message' => 'Unsupported request.', 'error.data.argument' => 'path',
    ]],
]);

it('reports unexpected failures from an MCP tool in debug mode without exposing their details', function (): void {
    config(['instituta.mcp.enabled' => true, 'app.debug' => true]);
    $seed = seedOwnerKey();
    Exceptions::fake();
    $connection = DB::connection();
    $organisationRead = 'select '.$connection->getQueryGrammar()->wrap('id').' from '.$connection->getQueryGrammar()->wrapTable('organisations').' where ';
    $connection->beforeExecuting(static function (string $query) use ($organisationRead): void {
        if (str_starts_with($query, $organisationRead)) {
            throw new LogicException('Private tool implementation details.');
        }
    });

    mcpHttpCall($seed['plain'], 'tools/call', ['name' => 'instituta_changes', 'arguments' => ['since' => '2026-01-01T00:00:00Z']])
        ->assertOk()->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', '[request_failed] The MCP tool request failed.')
        ->assertDontSee('Private tool implementation details.');

    Exceptions::assertReported(LogicException::class);
});

it('stops starting database statements at the ten-second MCP window', function (): void {
    $connection = DB::connection();

    if (! in_array($connection->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('This regression needs an engine with the MCP database budget enabled.');
    }

    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $elapsedNanoseconds = 0;
    $this->app->bind(McpDatabaseBudgetService::class, function () use (&$elapsedNanoseconds): McpDatabaseBudgetService {
        return new McpDatabaseBudgetService(static function () use (&$elapsedNanoseconds): int {
            return $elapsedNanoseconds;
        });
    });

    $grammar = $connection->getQueryGrammar();
    $organisationRead = 'select '.$grammar->wrap('id').' from '.$grammar->wrapTable('organisations').' where ';
    $hasQueriedInWindow = false;
    $connection->beforeExecuting(static function (string $query) use ($connection, $organisationRead, &$hasQueriedInWindow, &$elapsedNanoseconds): void {
        if (! $hasQueriedInWindow && str_starts_with($query, $organisationRead)) {
            $elapsedNanoseconds = 9_999_999_999;
            $hasQueriedInWindow = $connection->scalar('select 1') !== null;
            $elapsedNanoseconds = 10_000_000_000;
        }
    });

    $call = fn (): TestResponse => mcpHttpCall($seed['plain'], 'tools/call', [
        'name' => 'instituta_search', 'arguments' => ['q' => '...', 'mode' => 'keyword'],
    ]);

    Exceptions::fake();
    $call()->assertOk()->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', '[database_timeout] The MCP database time limit was reached. Narrow the request or try again later. Retry after 5 s.');
    expect($hasQueriedInWindow)->toBeTrue();
    // Later statements of the request are refused too, but the monitor receives one summary from one place.
    Exceptions::assertNotReported(McpDatabaseTimeoutException::class);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (McpDatabaseBudgetExhaustedException $exhaustion): bool => $exhaustion->context()['mcp_method'] === 'tools/call'
        && $exhaustion->context()['mcp_tool'] === 'instituta_search'
        && $exhaustion->context()['refused_statements'] >= 1
        && str_starts_with((string) $exhaustion->context()['first_refused_at'], 'app/'));

    $call()->assertOk()->assertJsonPath('result.isError', false);
    Exceptions::assertReportedCount(1);
});

it('preserves the audited guidance when optional lesson queries reach their cutoff', function (string $tool, string $argument): void {
    $connection = DB::connection();
    $driver = $connection->getDriverName();
    if (! in_array($driver, ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('This regression needs an engine with the MCP database budget enabled.');
    }

    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false]);
    $seed = seedOwnerKey();
    $seed['source']->update(['maximum_trust_level' => TrustLevelEnum::Authoritative, 'trust_level' => TrustLevelEnum::Authoritative]);
    $rule = Item::factory()->for($seed['source'])->create([
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'title' => 'Warehouse dispatch policy',
        'type' => 'rule',
        'severity' => 'must',
        'trust_level' => TrustLevelEnum::Authoritative,
    ]);
    ItemSection::factory()->for($rule)->create(['body' => 'Record warehouse dispatch before the shipment leaves.']);
    $vault = VaultVersion::factory()->for($seed['org'])->create(['sequence' => 1]);
    app(PublishVaultSnapshotAction::class)->writeRevisions($vault, [$rule->id]);

    $elapsedNanoseconds = 0;
    app()->bind(McpDatabaseBudgetService::class, static function () use (&$elapsedNanoseconds): McpDatabaseBudgetService {
        return new McpDatabaseBudgetService(static function () use (&$elapsedNanoseconds): int {
            return $elapsedNanoseconds;
        });
    });

    $sessionLimit = static fn (): string => (string) $connection->getPdo()->query(
        $driver === 'mysql' ? 'SELECT @@SESSION.max_execution_time' : "SELECT setting FROM pg_settings WHERE name = 'statement_timeout'",
    )->fetchColumn();
    $originalLimit = $sessionLimit();
    $recallLimit = null;
    $auditLimit = null;
    $connection->beforeExecuting(static function (string $query) use ($sessionLimit, &$recallLimit, &$auditLimit, &$elapsedNanoseconds): void {
        if ($recallLimit === null && in_array(AgentLessonRecallService::class, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'class'), true)) {
            $recallLimit = $sessionLimit();
            $elapsedNanoseconds = 7_500_000_000;
        }
        if (str_starts_with($query, 'insert into') && str_contains($query, 'contract_calls')) {
            $auditLimit = $sessionLimit();
        }
    });

    mcpHttpCall($seed['plain'], 'tools/call', ['name' => $tool, 'arguments' => [
        $argument => 'Record warehouse dispatch', 'product_id' => $seed['product']->id, 'as_of' => $vault->label,
    ]])->assertOk()
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.snapshot', $vault->label)
        ->assertJsonPath('result.structuredContent.rules.0.item', $rule->id)
        ->assertJsonPath('result.structuredContent.lessons', [])
        ->assertJsonPath('result.structuredContent.lessons_reason', 'unavailable');

    expect(ContractCall::query()->where('tool_or_endpoint', $tool)->sole()->response_token_estimate)->toBeGreaterThan(0)
        ->and(DB::table('agent_lesson_deliveries')->count())->toBe(0)
        ->and((int) $recallLimit)->toBeGreaterThan(0)->toBeLessThanOrEqual(2000)
        ->and((int) $auditLimit)->toBe((int) $originalLimit > 0 ? min((int) $originalLimit, 8000) : 8000)
        ->and($sessionLimit())->toBe($originalLimit);
})->with([
    'check' => ['instituta_check', 'action_description'],
    'context' => ['instituta_context', 'q'],
]);

it('gives completed MCP reads a bounded audit window', function (string $tool, string $argument, string $auditTool, int $auditNanoseconds, bool $canAudit): void {
    $connection = DB::connection();
    if (! in_array($connection->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('This regression needs an engine with the MCP database budget enabled.');
    }

    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false]);
    $seed = seedOwnerKey();
    $seed['source']->update(['maximum_trust_level' => TrustLevelEnum::Authoritative, 'trust_level' => TrustLevelEnum::Authoritative]);
    $rule = createExportRule($seed['source'], 'shipment-approval', ['title' => 'Shipment approval']);
    ItemSection::factory()->for($rule)->create(['body' => 'Record shipment approval before dispatch.']);
    $elapsedNanoseconds = 0;
    app()->bind(McpDatabaseBudgetService::class, static function () use (&$elapsedNanoseconds): McpDatabaseBudgetService {
        return new McpDatabaseBudgetService(static function () use (&$elapsedNanoseconds): int {
            return $elapsedNanoseconds;
        });
    });

    $connection->beforeExecuting(static function (string $query) use (&$elapsedNanoseconds, $auditNanoseconds): void {
        // The handler can finish work inside its window and reach its final audit just outside it.
        if (str_starts_with($query, 'insert into') && str_contains($query, 'contract_calls')) {
            $elapsedNanoseconds = $auditNanoseconds;
        }
    });

    Exceptions::fake();
    $response = mcpHttpCall($seed['plain'], 'tools/call', ['name' => $tool, 'arguments' => [
        $argument => $argument === 'id' ? $rule->id : 'Record shipment approval',
        'product_id' => $seed['product']->id,
    ]])->assertOk()->assertJsonPath('result.isError', ! $canAudit);

    $audits = ContractCall::query()->where('tool_or_endpoint', $auditTool);
    if (! $canAudit) {
        $response->assertJsonPath('result._meta.instituta/error.code', 'database_timeout');
        expect($audits->exists())->toBeFalse();
        Exceptions::assertReported(McpDatabaseBudgetExhaustedException::class);

        return;
    }

    $response->assertJsonPath($argument === 'id' ? 'result.structuredContent.item.id' : 'result.structuredContent.rules.0.item', $rule->id);
    expect($audits->sole()->response_token_estimate)->toBeGreaterThan(0);
    Exceptions::assertNotReported(McpDatabaseBudgetExhaustedException::class);
})->with([
    'check' => ['instituta_check', 'action_description', 'instituta_check', 10_100_000_000, true],
    'context' => ['instituta_context', 'q', 'instituta_context', 10_100_000_000, true],
    'read' => ['instituta_read', 'id', 'instituta_get', 10_100_000_000, true],
    'past the audit window' => ['instituta_read', 'id', 'instituta_get', 13_000_000_000, false],
]);

it('reserves the grace window for audit statements in the same MCP request', function (): void {
    if (! in_array(DB::getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('This regression needs an engine with the MCP database budget enabled.');
    }

    $elapsedNanoseconds = 0;
    app()->bind(McpDatabaseBudgetService::class, static function () use (&$elapsedNanoseconds): McpDatabaseBudgetService {
        return new McpDatabaseBudgetService(static function () use (&$elapsedNanoseconds): int {
            return $elapsedNanoseconds;
        });
    });

    Route::post('/test-mcp-audit-window', static function () use (&$elapsedNanoseconds) {
        $budget = request()->attributes->get(McpDatabaseBudgetService::REQUEST_ATTRIBUTE);
        expect($budget)->toBeInstanceOf(McpDatabaseBudgetService::class);
        $elapsedNanoseconds = 11_000_000_000;
        expect(fn () => DB::scalar('select 1'))->toThrow(McpDatabaseTimeoutException::class);
        $budget->writeReadAudit(static function (): void {
            expect((int) DB::scalar('select 1'))->toBe(1);
        });
        expect(fn () => DB::scalar('select 1'))->toThrow(McpDatabaseTimeoutException::class);

        return response()->noContent();
    })->middleware(LimitMcpDatabaseWorkMiddleware::class);

    Exceptions::fake();
    $this->postJson('/test-mcp-audit-window')->assertNoContent();
    Exceptions::assertReported(fn (McpDatabaseBudgetExhaustedException $failure): bool => $failure->context()['refused_statements'] === 2);
});

/** Moves the MCP budget clock past its window just before the first statement that starts with the prefix. */
function exhaustMcpBudgetBefore(string $statementPrefix): void
{
    $connection = DB::connection();
    if (! in_array($connection->getDriverName(), ['mysql', 'pgsql'], true)) {
        test()->markTestSkipped('This regression needs an engine with the MCP database budget enabled.');
    }

    $elapsedNanoseconds = 0;
    app()->bind(McpDatabaseBudgetService::class, static function () use (&$elapsedNanoseconds): McpDatabaseBudgetService {
        return new McpDatabaseBudgetService(static function () use (&$elapsedNanoseconds): int {
            return $elapsedNanoseconds;
        });
    });
    // Registered before the budget's own listener, so the budget sees the moved clock for this statement.
    $connection->beforeExecuting(static function (string $query) use ($statementPrefix, &$elapsedNanoseconds): void {
        if (str_starts_with($query, $statementPrefix)) {
            $elapsedNanoseconds = 10_000_000_000;
        }
    });
}

it('reports several refused statements of one request once, at the first refused call site', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $grammar = DB::connection()->getQueryGrammar();
    // The key usage update swallows its refusal, so the request goes on and is refused again.
    exhaustMcpBudgetBefore('update '.$grammar->wrapTable('api_keys').' set ');
    Exceptions::fake();

    mcpHttpCall($seed['plain'], 'tools/call', ['name' => 'instituta_search', 'arguments' => ['q' => '...', 'mode' => 'keyword']])
        ->assertJsonPath('result.content.0.text', '[database_timeout] The MCP database time limit was reached. Narrow the request or try again later. Retry after 5 s.');

    Exceptions::assertNotReported(McpDatabaseTimeoutException::class);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (McpDatabaseBudgetExhaustedException $exhaustion): bool => $exhaustion->context()['refused_statements'] === 2
        && str_starts_with((string) $exhaustion->context()['first_refused_at'], 'app/Actions/TouchApiKeyUsageAction.php:'));
});

it('reports only known MCP method and tool names when the budget runs out', function (string $method, string $tool, string $expectedMethod, ?string $expectedTool): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $grammar = DB::connection()->getQueryGrammar();
    // Authentication updates the key before any method or tool runs.
    exhaustMcpBudgetBefore('update '.$grammar->wrapTable('api_keys').' set ');
    Exceptions::fake();

    mcpHttpCall($seed['plain'], $method, ['name' => $tool, 'arguments' => ['q' => '...']]);

    Exceptions::assertReported(fn (McpDatabaseBudgetExhaustedException $exhaustion): bool => $exhaustion->context()['mcp_method'] === $expectedMethod
        && $exhaustion->context()['mcp_tool'] === $expectedTool);
})->with([
    'registered tool' => ['tools/call', 'instituta_context', 'tools/call', 'instituta_context'],
    'token-shaped tool' => ['tools/call', 'sk_live_0123456789abcdef', 'tools/call', 'unknown'],
    'unknown method' => ['secret/0123456789abcdef', 'instituta_context', 'unknown', null],
]);

it('keeps the MCP response when the budget summary cannot be reported', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $grammar = DB::connection()->getQueryGrammar();
    exhaustMcpBudgetBefore('select '.$grammar->wrap('id').' from '.$grammar->wrapTable('organisations').' where ');
    app(ExceptionHandler::class)->reportable(static function (McpDatabaseBudgetExhaustedException $exhaustion): never {
        throw new RuntimeException('The exception monitor is unavailable.');
    });

    mcpHttpCall($seed['plain'], 'tools/call', ['name' => 'instituta_search', 'arguments' => ['q' => '...', 'mode' => 'keyword']])
        ->assertJsonPath('result.content.0.text', '[database_timeout] The MCP database time limit was reached. Narrow the request or try again later. Retry after 5 s.');
});

it('limits native MCP statements and restores the session for later queries', function (): void {
    $connection = DB::connection();
    $driver = $connection->getDriverName();

    if (! in_array($driver, ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('This regression needs a MySQL or PostgreSQL statement timeout.');
    }

    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $pdo = $connection->getPdo();
    $readLimit = $driver === 'pgsql' ? "SELECT setting FROM pg_settings WHERE name = 'statement_timeout'" : 'SELECT @@SESSION.max_execution_time';
    $slowSelect = $driver === 'pgsql' ? 'SELECT pg_sleep(0.25)' : 'SELECT 1 WHERE SLEEP(0.25) = 0';
    $lowerLimit = $driver === 'pgsql' ? 'SET SESSION statement_timeout = 100' : 'SET SESSION max_execution_time = 100';
    $previousLimit = $pdo->query($readLimit)->fetchColumn();
    $grammar = $connection->getQueryGrammar();
    $organisationRead = 'select '.$grammar->wrap('id').' from '.$grammar->wrapTable('organisations').' where ';
    $observedLimit = null;
    $connection->beforeExecuting(static function (string $query) use ($connection, $pdo, $organisationRead, $readLimit, $lowerLimit, $slowSelect, &$observedLimit): void {
        if ($observedLimit === null && str_starts_with($query, $organisationRead)) {
            $observedLimit = (int) $pdo->query($readLimit)->fetchColumn();
            $pdo->exec($lowerLimit);
            $connection->select($slowSelect);
        }
    });

    mcpHttpCall($seed['plain'], 'tools/call', [
        'name' => 'instituta_context', 'arguments' => ['q' => 'brand'],
    ])->assertOk()->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', '[database_timeout] The MCP database time limit was reached. Narrow the request or try again later. Retry after 5 s.');

    expect($observedLimit)->toBeGreaterThan(0)->toBeLessThanOrEqual(8000)
        ->and($pdo->query($readLimit)->fetchColumn())->toBe($previousLimit);
});

it('filters catalog pages and still resolves the outline of an item named page', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $draftRules = Item::factory()->state([
        'source_id' => $seed['source']->id,
        'area' => 'rules',
        'type' => 'rule',
        'status' => ItemStatusEnum::Draft]);
    $matchingItems = $draftRules->count(2)->create()->sortBy('id')->values();
    $draftRules->create(['area' => 'style']);
    $draftRules->create(['type' => 'guide']);
    $outlineItem = $draftRules->create(['stable_key' => 'page', 'status' => ItemStatusEnum::Active]);
    ItemSection::factory()->create(['item_id' => $outlineItem->id, 'heading' => 'Page outline']);

    $call = fn (string $method, array $parameters): TestResponse => mcpHttpCall($seed['plain'], $method, $parameters);
    $templates = $call('resources/templates/list', [])->assertOk()->json('result.resourceTemplates');
    expect(array_column($templates, 'uriTemplate'))->toContain('instituta://catalog/page/{cursor}{?area,type,status,limit}');

    $filters = '?area=rules&type=rule&status=draft&limit=1';
    $page = json_decode($call('resources/read', ['uri' => 'instituta://catalog/page/first'.$filters])
        ->assertOk()->json('result.contents.0.text'), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($page['items'], 'id'))->toBe([$matchingItems[0]->id])
        ->and($page['next_cursor'])->toBeString()->not->toBeEmpty();

    $next = json_decode($call('resources/read', ['uri' => 'instituta://catalog/page/'.rawurlencode($page['next_cursor']).$filters])
        ->assertOk()->json('result.contents.0.text'), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($next['items'], 'id'))->toBe([$matchingItems[1]->id])
        ->and($next['next_cursor'])->toBeNull();

    $outline = json_decode($call('resources/read', ['uri' => 'instituta://items/page/outline'])
        ->assertOk()->json('result.contents.0.text'), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($outline['sections'], 'heading'))->toBe(['Page outline']);
});

it('filters proposal pages by status and limit inside the write perimeter', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $writeKey = app(CreateApiKeyAction::class)->execute(
        $seed['principal'], 'Proposal browse', ScopeTypeEnum::Organisation, $seed['org']->id, RoleEnum::Owner, VisibilityEnum::Restricted,
        scopes: [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value], expiresAt: now()->addDay());
    $factory = Proposal::factory()->state(['proposed_by_principal_id' => $seed['principal']->id]);
    $factory->create();
    $accepted = $factory->accepted()->count(2)->create()->sortBy('id')->values();
    Proposal::factory()->accepted()->create();

    $read = fn (string $uri): TestResponse => mcpHttpCall($writeKey['plain'], 'resources/read', ['uri' => $uri]);
    $filters = '?status=accepted&limit=1';
    $page = json_decode($read('instituta://proposals/page/first'.$filters)->assertOk()
        ->json('result.contents.0.text'), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($page['proposals'], 'id'))->toBe([$accepted[0]->id])
        ->and($page['next_cursor'])->toBeString()->not->toBeEmpty();

    $next = json_decode($read('instituta://proposals/page/'.rawurlencode($page['next_cursor']).$filters)->assertOk()
        ->json('result.contents.0.text'), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($next['proposals'], 'id'))->toBe([$accepted[1]->id])
        ->and($next['next_cursor'])->toBeNull();

    $read('instituta://proposals/page/first?status=invalid')
        ->assertBadRequest()->assertJsonPath('error.code', -32602);
});

it('lists only items inside the key perimeter and audits the call', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();

    $itemA = Item::factory()->create([
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'source_id' => $seed['source']->id,
        'title' => 'Visible',
        'visibility' => VisibilityEnum::Internal,
        'area' => 'rules',
        'path' => 'rules/visible.md',
        'stable_key' => 'rules/visible']);

    $orgB = Organisation::factory()->create();
    $sourceB = Source::factory()->create(['organisation_id' => $orgB->id]);
    $itemB = Item::factory()->create([
        'organisation_id' => $orgB->id,
        'source_id' => $sourceB->id,
        'title' => 'Secret other tenant',
        'visibility' => VisibilityEnum::Internal,
        'path' => 'rules/other.md',
        'stable_key' => 'rules/other']);

    mcpHttpCall($seed['plain'], 'resources/read', ['uri' => 'instituta://catalog/page/first'])
        ->assertOk()
        ->assertSee($itemA->id)
        ->assertDontSee($itemB->id);

    expect(ContractCall::query()->where('tool_or_endpoint', 'instituta_list')->count())->toBe(1);
});

it('answers a cross-tenant get like a missing item instead of leaking existence', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();

    $orgB = Organisation::factory()->create();
    $sourceB = Source::factory()->create(['organisation_id' => $orgB->id]);
    $foreign = Item::factory()->create([
        'organisation_id' => $orgB->id,
        'source_id' => $sourceB->id,
        'title' => 'Foreign',
        'path' => 'notes/foreign.md',
        'stable_key' => 'notes/foreign']);

    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($seed['key']->fresh('principal'));
    request()->attributes->set('instituta.api_key', $seed['key']);
    request()->attributes->set('instituta.perimeter', $perimeter);

    HttpBrainServer::tool(InstitutaReadTool::class, ['id' => $foreign->id])
        ->assertHasErrors(['[not_found] No readable item has this id.']);
});

it('honours an active freeze by serving only pinned commits', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();

    $pinned = Item::factory()->create([
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'source_id' => $seed['source']->id,
        'commit' => 'aaa111',
        'title' => 'Pinned',
        'path' => 'rules/pinned.md',
        'stable_key' => 'rules/pinned']);
    Item::factory()->create([
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'source_id' => $seed['source']->id,
        'commit' => 'bbb222',
        'title' => 'Newer',
        'path' => 'rules/newer.md',
        'stable_key' => 'rules/newer']);

    $vault = VaultVersion::factory()->create([
        'organisation_id' => $seed['org']->id,
        'label' => 'instituta@v1',
        'source_commits' => [$seed['source']->id => 'aaa111']]);
    ContextFreeze::factory()->create([
        'organisation_id' => $seed['org']->id,
        'company_id' => null,
        'product_id' => null,
        'vault_version_id' => $vault->id,
        'frozen_by_principal_id' => $seed['principal']->id,
        'frozen_at' => now(),
        'lifted_at' => null]);

    $catalog = mcpHttpCall($seed['plain'], 'resources/read', ['uri' => 'instituta://catalog/page/first?status=active'])
        ->assertOk()->json('result.contents.0.text');
    expect($catalog)->toContain($pinned->id, '"frozen":true', $vault->id)->not->toContain('rules/newer');
});

it('searches inside the perimeter over HTTP MCP', function (): void {
    skipUnlessKeywordSearchSupported();

    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();

    $item = Item::factory()->create([
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'source_id' => $seed['source']->id,
        'title' => 'Brand voice',
        'summary' => 'Brand voice rules',
        'path' => 'rules/brand.md',
        'stable_key' => 'rules/brand',
        'visibility' => VisibilityEnum::Internal]);
    ItemSection::factory()->create([
        'item_id' => $item->id,
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'anchor' => 'body',
        'heading' => 'Body',
        'body' => 'Use a calm teal brand voice.']);

    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($seed['key']->fresh('principal'));
    request()->attributes->set('instituta.api_key', $seed['key']);
    request()->attributes->set('instituta.perimeter', $perimeter);

    HttpBrainServer::tool(InstitutaSearchTool::class, ['q' => 'brand voice'])
        ->assertOk()
        ->assertStructuredContent(function (AssertableJson $json) use ($item): void {
            $ids = collect($json->toArray()['results'] ?? [])->pluck('id')->all();
            expect($ids)->toContain($item->id);
            $json->etc();
        });
});

it('exposes scopes for the authenticated key', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($seed['key']->fresh('principal'));
    request()->attributes->set('instituta.api_key', $seed['key']);
    request()->attributes->set('instituta.perimeter', $perimeter);

    HttpBrainServer::resource(InstitutaIdentityResource::class)
        ->assertOk()
        ->assertSee(['"scope_type":"organisation"', $seed['org']->id, $seed['principal']->id]);
});

it('returns a section when present', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $item = Item::factory()->create([
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'source_id' => $seed['source']->id,
        'path' => 'rules/sec.md',
        'stable_key' => 'rules/sec']);
    ItemSection::factory()->create([
        'item_id' => $item->id,
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'anchor' => 'overview',
        'heading' => 'Overview',
        'level' => 2,
        'position' => 0,
        'body' => 'Hello',
        'blocks' => [['type' => 'paragraph', 'text' => 'Hello']]]);

    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($seed['key']->fresh('principal'));
    request()->attributes->set('instituta.api_key', $seed['key']);
    request()->attributes->set('instituta.perimeter', $perimeter);

    HttpBrainServer::tool(
        InstitutaReadTool::class,
        ['id' => $item->id, 'anchor' => 'overview', 'format' => 'full'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('section.anchor', 'overview')
            ->where('section.body', 'Hello')
            ->etc());
});

it('returns outline get table resolve and graph for in-perimeter items', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();

    $item = Item::factory()->create([
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'source_id' => $seed['source']->id,
        'path' => 'rules/full.md',
        'stable_key' => 'rules/full',
        'title' => 'Full item',
        'resolution_key' => 'theme.primary',
        'visibility' => VisibilityEnum::Internal]);
    ItemSection::factory()->create([
        'item_id' => $item->id,
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'anchor' => 'body',
        'heading' => 'Body',
        'level' => 2,
        'position' => 0,
        'body' => 'Section body',
        'blocks' => [['type' => 'paragraph', 'text' => 'Section body']]]);
    $table = StructuredTable::factory()->create([
        'item_id' => $item->id,
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'table_key' => 'tokens',
        'columns' => ['name', 'value'],
        'position' => 0]);
    StructuredRow::factory()->create([
        'structured_table_id' => $table->id,
        'item_id' => $item->id,
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'values' => ['name' => 'primary', 'value' => '#0F766E'],
        'position' => 0]);
    StructuredRow::factory()->create([
        'structured_table_id' => $table->id,
        'item_id' => $item->id,
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'values' => ['name' => 'muted', 'value' => '#94A3B8'],
        'position' => 1]);

    $neighbour = Item::factory()->create([
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'source_id' => $seed['source']->id,
        'path' => 'rules/neighbour.md',
        'stable_key' => 'rules/neighbour',
        'title' => 'Neighbour']);
    ItemLink::factory()->create([
        'from_item_id' => $item->id,
        'to_item_id' => $neighbour->id,
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'target' => $neighbour->stable_key,
        'relation' => 'links_to']);

    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($seed['key']->fresh('principal'));
    request()->attributes->set('instituta.api_key', $seed['key']);
    request()->attributes->set('instituta.perimeter', $perimeter);

    HttpBrainServer::tool(InstitutaReadTool::class, ['id' => $item->id])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('item.id', $item->id)
            ->has('item.sections')
            ->has('item.tables')
            ->etc());

    HttpBrainServer::resource(InstitutaItemOutlineResource::class, ['reference' => rawurlencode($item->stable_key)])
        ->assertOk()
        ->assertSee(['"stable_key":"rules/full"', '"anchor":"body"']);

    HttpBrainServer::resource(InstitutaItemTableResource::class, [
        'reference' => $item->id,
        'table_key' => 'tokens'])
        ->assertOk()
        ->assertSee(['"table_key":"tokens"', '#0F766E', '#94A3B8']);

    HttpBrainServer::resource(InstitutaResolvedProductResource::class, ['product_id' => $seed['product']->id])
        ->assertOk()
        ->assertSee('"resolution_key":"theme.primary"');

    HttpBrainServer::resource(InstitutaItemGraphResource::class, ['reference' => $item->id, 'depth' => '1'])
        ->assertOk()
        ->assertSee([$item->id, $neighbour->id, 'links_to']);
});

it('loads the graph neighbours with one perimeter query per link batch', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $root = Item::factory()->create(['source_id' => $seed['source']->id]);
    $neighbours = Item::factory()->count(5)->create(['source_id' => $seed['source']->id]);
    foreach ($neighbours as $neighbour) {
        ItemLink::factory()->create(['from_item_id' => $root->id, 'to_item_id' => $neighbour->id, 'target' => $neighbour->stable_key]);
    }

    $connection = DB::connection();
    $connection->enableQueryLog();
    try {
        $response = mcpHttpCall($seed['plain'], 'resources/read', ['uri' => 'instituta://items/'.$root->id.'/graph/1'])
            ->assertOk()->json('result.contents.0.text');
        $queries = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    $graph = json_decode($response, true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($graph['nodes'], 'id'))->toEqualCanonicalizing([$root->id, ...$neighbours->modelKeys()])
        ->and($graph['edges'])->toHaveCount(5)
        ->and(array_filter($queries, fn (array $entry): bool => preg_match('/\bfrom \(select \* from ["`]brain_scoped_items["`] as ["`]items["`]\s+where /i', $entry['query']) === 1))
        ->toHaveCount(2);
});

it('advertises the brain tools with structured output and operation hints', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $seed['key']->forceFill(['scopes' => [ApiKeyScopeEnum::BrainWrite->value]])->save();

    $tools = $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
            ...mcpHeaders(), 'Authorization' => 'Bearer '.$seed['plain']])->assertOk()->json('result.tools');

    expect(array_column($tools, 'name'))->toBe([
        'instituta_context', 'instituta_check', 'instituta_export', 'instituta_search', 'instituta_read', 'instituta_identity', 'instituta_changes',
        'instituta_propose', 'instituta_feedback', 'instituta_stats']);

    foreach ($tools as $tool) {
        $isReadOnly = in_array($tool['name'], ['instituta_context', 'instituta_check', 'instituta_export', 'instituta_search', 'instituta_read', 'instituta_identity', 'instituta_changes', 'instituta_stats'], true);
        $isOpenWorld = in_array($tool['name'], ['instituta_context', 'instituta_search'], true);
        expect($tool['outputSchema']['type'])->toBe('object')
            ->and($tool['outputSchema']['properties'])->not->toBeEmpty()
            ->and($tool['annotations']['readOnlyHint'])->toBe($isReadOnly)
            ->and($tool['annotations']['idempotentHint'])->toBe($isReadOnly)
            ->and($tool['annotations']['destructiveHint'])->toBeFalse()
            ->and($tool['annotations']['openWorldHint'])->toBe($isOpenWorld);
    }
});

it('matches published retrieval and feedback schemas for real MCP results', function (): void {
    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false]);
    $seed = seedOwnerKey();
    $fleetSource = Source::factory()->create(['organisation_id' => $seed['org']->id, 'trust_level' => TrustLevelEnum::Authoritative]);
    $seed['source']->update(['trust_level' => TrustLevelEnum::Authoritative]);
    $referenceSource = Source::factory()->create(['organisation_id' => $seed['org']->id, 'trust_level' => TrustLevelEnum::Reference]);
    $query = 'modal footer primary action standard';
    $sections = [];

    foreach ([
        [$fleetSource, 'fleet-default', 'fleet', RuleSeverityEnum::Must, 'primary-action'],
        [$seed['source'], 'product-exception', 'product', RuleSeverityEnum::Must, 'primary-action'],
        [$fleetSource, 'fleet-guidance', 'fleet', RuleSeverityEnum::Should, 'secondary-action'],
        [$fleetSource, 'fleet-option', 'fleet', RuleSeverityEnum::May, 'optional-action'],
        [$referenceSource, 'reference-note', null, null, 'background'],
    ] as [$source, $stableKey, $scope, $severity, $resolutionKey]) {
        $item = Item::factory()->create([
            'source_id' => $source->id,
            'company_id' => $source->company_id,
            'product_id' => $source->product_id,
            'type' => $scope === null ? 'note' : 'rule',
            'trust_level' => $source->trust_level,
            'severity' => $severity,
            'area' => 'ui',
            'stable_key' => $stableKey,
            'resolution_key' => $resolutionKey,
            'title' => $query,
            'summary' => $query,
        ]);
        $sections[$stableKey] = ItemSection::factory()->create([
            'item_id' => $item->id, 'heading' => $query, 'body' => $query, 'markdown' => $query,
        ]);
    }

    $schemas = McpOutputSchemaAssertions::fromDiscovery(mcpHttpCall($seed['plain'], 'tools/list', []));
    $call = function (string $tool, array $arguments) use ($seed, $schemas): TestResponse {
        $response = mcpHttpCall($seed['plain'], 'tools/call', ['name' => $tool, 'arguments' => $arguments]);
        $schemas->assertOutput($tool, $response);

        return $response;
    };

    $arguments = ['q' => $query, 'product_id' => $seed['product']->id];
    $context = $call('instituta_context', $arguments)
        ->assertJsonPath('result.structuredContent.mode', 'keyword')->json('result.structuredContent');
    expect(array_column($context['sections'], 'policy_scope', 'stable_key'))->toMatchArray([
        'fleet-guidance' => 'fleet', 'product-exception' => 'product', 'reference-note' => null,
    ])->not->toHaveKey('fleet-default')
        ->and(array_column($context['rules'], 'severity'))->toContain('must', 'should', 'may')
        ->and(array_column($context['rules'], 'policy_scope'))->toContain('fleet', 'product')
        ->and(array_column($context['sections'], 'trust'))->toContain('authoritative', 'untrusted')
        ->and(array_column($context['sections'], 'authority'))->toContain('governing', 'evidence')
        ->and(array_column($context['resolved'], 'policy_scope'))->toContain('fleet', 'product', null);

    $call('instituta_context', [...$arguments, 'budget' => 500])->assertJsonPath(
        'result.structuredContent.omitted', fn (array $omitted): bool => $omitted !== []);
    $search = $call('instituta_search', [...$arguments, 'mode' => 'keyword'])
        ->assertJsonPath('result.structuredContent.mode', 'keyword')->json('result.structuredContent.results');
    expect(array_column($search, 'policy_scope'))->toContain('fleet', 'product', null)
        ->and(array_column($search, 'overridden_for_product', 'stable_key'))->toHaveKey('fleet-default', true)
        ->and(array_column($search, 'trust'))->toContain('authoritative', 'untrusted')
        ->and(array_column(array_merge(...array_column($search, 'hits')), 'authority'))->toContain('governing', 'evidence');

    config(['ai.embeddings.enabled' => true, 'ai.embeddings.dimensions' => 2]);
    Embeddings::fake([[[1.0, 0.0]], [[1.0, 0.0]]]);
    $call('instituta_context', $arguments)->assertJsonPath('result.structuredContent.mode', 'hybrid');
    foreach (['hybrid', 'semantic'] as $mode) {
        $call('instituta_search', [...$arguments, 'mode' => $mode])->assertJsonPath('result.structuredContent.mode', $mode);
    }

    $fleet = $sections['fleet-default'];
    $note = $sections['reference-note'];
    $call('instituta_read', ['id' => $fleet->item_id])->assertJsonPath('result.structuredContent.item.trust', 'authoritative');
    $call('instituta_read', ['id' => $note->item_id])->assertJsonPath('result.structuredContent.item.trust', 'untrusted');
    mcpHttpCall($seed['plain'], 'tools/call', ['name' => 'instituta_read', 'arguments' => ['id' => 'missing']])
        ->assertJsonPath('result.isError', true)->assertJsonPath('result._meta.instituta/error.code', 'not_found');
    $call('instituta_read', ['id' => $fleet->item_id, 'anchor' => 'missing'])->assertJsonPath('result.structuredContent.section', null);
    $call('instituta_read', ['id' => $fleet->item_id, 'anchor' => $fleet->anchor])
        ->assertJsonPath('result.structuredContent.section.authority', 'governing');
    $call('instituta_read', ['sections' => [
        ['item' => $note->item_id, 'anchor' => $note->anchor],
        ['item' => $fleet->item_id, 'anchor' => 'missing'],
    ]])->assertJsonPath('result.structuredContent.sections.0.section.authority', 'evidence')
        ->assertJsonPath('result.structuredContent.sections.1.error', 'not_found');

    foreach (ItemChangeKindEnum::cases() as $kind) {
        $isUpdate = $kind === ItemChangeKindEnum::Updated;
        $source = $isUpdate ? $referenceSource : $fleetSource;
        ItemChange::query()->create([
            'organisation_id' => $seed['org']->id, 'source_id' => $source->id, 'item_id' => $isUpdate ? $note->item_id : $fleet->item_id,
            'kind' => $kind, 'stable_key' => 'test-'.$kind->value, 'path' => $kind->value.'.md',
            'title' => $query, 'area' => 'ui', 'trust_level' => $source->trust_level, 'visibility' => VisibilityEnum::Internal,
            'status' => ItemStatusEnum::Active, 'changed_sections' => $isUpdate ? [$note->anchor] : null, 'changed_at' => now(),
        ]);
    }

    $changes = $call('instituta_changes', ['since' => now()->subDay()->toIso8601String()])->json('result.structuredContent.changes');
    expect(array_column($changes, 'kind'))->toEqualCanonicalizing(['created', 'updated', 'moved', 'removed'])
        ->and(array_column($changes, 'trust'))->toContain('authoritative', 'untrusted')
        ->and(array_column($changes, 'changed_sections'))->toContain(null, [$note->anchor]);
    $call('instituta_feedback', ['kind' => 'missing', 'summary' => 'Document the modal footer.'])
        ->assertJsonPath('result.structuredContent.status', 'open');

    $resolved = mcpHttpCall($seed['plain'], 'resources/read', ['uri' => 'instituta://products/'.$seed['product']->id.'/resolved'])->assertOk();
    $entries = json_decode($resolved->json('result.contents.0.text'), true, flags: JSON_THROW_ON_ERROR)['entries'];
    expect(array_column($entries, 'policy_scope'))->toContain('fleet', 'product', null);
});

it('authenticates a valid bearer key over HTTP MCP', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();

    $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
            'capabilities' => [],
            'clientInfo' => ['name' => 'test', 'version' => '0']]], [
                ...mcpHeaders(),
                'Authorization' => 'Bearer '.$seed['plain']])->assertOk()
        ->assertJsonPath('result.serverInfo.name', 'Instituta Brain');
});

it('records an MCP key on first use and immediately when the client IP changes', function (): void {
    config([
        'instituta.mcp.enabled' => true,
        'api-keys.usage_throttle_seconds' => 60,
        'api-keys.usage_bypass_throttle_on_ip_change' => true,
    ]);
    $seed = seedOwnerKey();
    expect($seed['key']->fresh()->last_used_at)->toBeNull();

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10']);
    mcpHttpCall($seed['plain'], 'tools/list', [])->assertOk();
    $firstUse = $seed['key']->fresh();
    expect($firstUse->last_used_at)->not->toBeNull()
        ->and($firstUse->last_used_ip)->toBe('192.0.2.10');

    $this->travel(15)->seconds();
    mcpHttpCall($seed['plain'], 'tools/list', [])->assertOk();
    expect($seed['key']->fresh()->last_used_at?->equalTo($firstUse->last_used_at))->toBeTrue();

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.11']);
    mcpHttpCall($seed['plain'], 'tools/list', [])->assertOk();
    $lastUse = $seed['key']->fresh();
    expect($lastUse->last_used_ip)->toBe('192.0.2.11')
        ->and($lastUse->last_used_at?->greaterThan($firstUse->last_used_at))->toBeTrue();
});

it('omits proposals from discovery for a read-only key and refuses a direct write', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $seed['key']->forceFill(['scopes' => [ApiKeyScopeEnum::BrainRead->value]])->save();

    $tools = mcpHttpCall($seed['plain'], 'tools/list', [])->assertOk()->json('result.tools');
    expect(array_column($tools, 'name'))->toContain('instituta_read')->not->toContain('instituta_propose');

    $call = mcpHttpCall($seed['plain'], 'tools/call', ['name' => 'instituta_propose', 'arguments' => []]);
    $call->assertOk()->assertJsonPath('result.isError', true);
    expect($call->json('result.content.0.text'))->toContain('ability_missing');
});

it('describes proposal discovery for a member key with public visibility', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $issued = app(CreateApiKeyAction::class)->execute(
        $seed['principal'], 'Public references', ScopeTypeEnum::Organisation, $seed['org']->id,
        RoleEnum::Member, VisibilityEnum::Public, [ApiKeyScopeEnum::BrainWrite->value],
    );

    $tools = mcpHttpCall($issued['plain'], 'tools/list', [])->assertOk()->json('result.tools');
    $summary = app(ApiKeyEffectiveAccessService::class)->forKey($issued['key']);

    expect(array_column($tools, 'name'))->toContain('instituta_propose')
        ->and($summary['can'])->toContain('open or edit its change proposals');
});

it('describes the ceiling perimeter accepted by requests when the principal still covers the scope', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $issued = app(CreateApiKeyAction::class)->execute(
        $seed['principal'], 'Rules reader', ScopeTypeEnum::Organisation, $seed['org']->id,
        RoleEnum::Member, VisibilityEnum::Public, areas: ['rules'],
    );

    app(BrainGrantGovernanceService::class)->provision(fn () => app(WriteResourceGrantAction::class)
        ->revoke($seed['grant']->publicId, $seed['org']->id, 'scope-updated'));
    createBrainGrant(['principal_id' => $seed['principal']->id, 'areas' => ['style']]);

    $tools = mcpHttpCall($issued['plain'], 'tools/list', [])->assertOk()->json('result.tools');
    $summary = app(ApiKeyEffectiveAccessService::class)->forKey($issued['key']);

    expect(array_column($tools, 'name'))->toContain('instituta_read')
        ->and($summary['can'])->toContain('read the brain', 'Areas: rules.');
});

it('lets a read key report a gap within its request rate limit', function (): void {
    $this->freezeSecond();
    Notification::fake();
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $seed['key']->forceFill(['rate_limit_per_minute' => 1])->save();
    $feedback = ['name' => 'instituta_feedback', 'arguments' => ['kind' => 'missing', 'summary' => 'A glossary entry is missing.']];

    $summary = app(ApiKeyEffectiveAccessService::class)->forKey($seed['key']);
    expect($summary['can'])->toContain('report gaps', 'request rate limit');
    mcpHttpCall($seed['plain'], 'tools/call', $feedback)->assertOk()
        ->assertJsonPath('result.structuredContent.status', 'open');
    mcpHttpCall($seed['plain'], 'tools/call', $feedback)->assertTooManyRequests()
        ->assertJsonPath('error.code', -32029)
        ->assertJsonPath('error.data.error', 'rate_limited')
        ->assertJsonPath('error.data.code', 'rate_limited')
        ->assertJsonPath('error.data.retry_after_seconds', 60)
        ->assertJsonPath('error.message', '[rate_limited] API key rate limit exceeded. Retry after 60 s.')
        ->assertHeader('Retry-After', '60')
        ->assertHeader('RateLimit-Policy', '"api-key";q=1;w=60')
        ->assertHeader('RateLimit', '"api-key";a=0;w=60');

    expect(GapReport::query()->count())->toBe(1);
});

it('rejects keys without brain:read over HTTP', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = seedOwnerKey();
    $seed['key']->forceFill(['scopes' => []])->save();

    $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
            'capabilities' => [],
            'clientInfo' => ['name' => 'test', 'version' => '0']]], [
                ...mcpHeaders(),
                'Authorization' => 'Bearer '.$seed['plain']])->assertForbidden();
});

it('accepts query aliases and identifies missing MCP search inputs', function (string $tool): void {
    $seed = seedOwnerKey();
    $call = fn (array $arguments): TestResponse => mcpHttpCall($seed['plain'], 'tools/call', ['name' => $tool, 'arguments' => $arguments]);

    $call(['query' => 'widget'])->assertJsonStructure(['result' => ['structuredContent']]);
    $call([])->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', fn (string $message): bool => str_contains($message, 'q (or query)'));
})->with(['instituta_search', 'instituta_context']);
