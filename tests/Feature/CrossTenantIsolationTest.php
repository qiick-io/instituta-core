<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Brain\Exceptions\DenylistHitException;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\ItemChangeKindEnum;
use App\Enums\ProposalStatusEnum;
use App\Mcp\Resources\InstitutaItemGraphResource;
use App\Mcp\Servers\HttpBrainServer;
use App\Mcp\Tools\Http\InstitutaFeedbackTool;
use App\Mcp\Tools\Http\InstitutaProposeTool;
use App\Mcp\Tools\Http\InstitutaReadTool;
use App\Models\Company;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\ItemChange;
use App\Models\ItemLink;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\StructuredTable;
use App\Models\User;
use App\Services\BrainEmbeddingService;
use App\Services\BrainRequestScopeService;
use App\Services\ClientExportService;
use App\Services\DenylistGuardService;
use App\Services\IndexedContractService;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\Fluent\AssertableJson;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Embeddings;
use Laravel\Mcp\Enums\ProtocolVersion;
use Qiick\Access\Testing\PerimeterConformanceService;

/**
 * Cross-tenant suite: one seed, assert no leakage across UI, MCP, REST,
 * search, graph (API + UI), resolved view, export, and proposals.
 */
function isolationSeed(): array
{
    $userA = User::factory()->create(['first_name' => 'Owner', 'last_name' => 'A']);
    $orgA = Organisation::factory()->create(['name' => 'Tenant A', 'slug' => 'tenant-a']);
    $companyA = Company::factory()->client()->create([
        'organisation_id' => $orgA->id,
        'slug' => 'client',
        'name' => 'Client A']);
    $productA = Product::factory()->create([
        'company_id' => $companyA->id,
        'slug' => 'app',
        'name' => 'App A',
        'inherits_from_parent' => true]);
    $sourceA = Source::factory()->create([
        'organisation_id' => $orgA->id,
        'company_id' => $companyA->id,
        'product_id' => $productA->id,
        'name' => 'source-a',
        'last_synced_commit' => 'aaa111']);
    $principalA = Principal::factory()->create([
        'organisation_id' => $orgA->id,
        'user_id' => $userA->id,
        'type' => 'person',
        'name' => $userA->name]);
    createBrainGrant([
        'principal_id' => $principalA->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $orgA->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted]);
    $keyA = app(CreateApiKeyAction::class)->execute(
        principal: $principalA,
        name: 'tenant-a',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $orgA->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted);

    $itemA = Item::factory()->create([
        'organisation_id' => $orgA->id,
        'company_id' => $companyA->id,
        'product_id' => $productA->id,
        'source_id' => $sourceA->id,
        'area' => 'rules',
        'title' => 'Tenant A rules',
        'path' => 'rules/a.md',
        'stable_key' => 'rules/a',
        'resolution_key' => 'brand.voice',
        'summary' => 'brand voice for tenant A',
        'visibility' => VisibilityEnum::Internal]);
    ItemSection::factory()->create([
        'item_id' => $itemA->id,
        'organisation_id' => $orgA->id,
        'company_id' => $companyA->id,
        'product_id' => $productA->id,
        'anchor' => 'body',
        'heading' => 'Body',
        'level' => 2,
        'position' => 0,
        'body' => 'brand voice for tenant A',
        'blocks' => [['type' => 'paragraph', 'text' => 'brand voice for tenant A']]]);

    $userB = User::factory()->create(['first_name' => 'Owner', 'last_name' => 'B']);
    $orgB = Organisation::factory()->create(['name' => 'Tenant B', 'slug' => 'tenant-b']);
    $companyB = Company::factory()->client()->create([
        'organisation_id' => $orgB->id,
        'slug' => 'client',
        'name' => 'Client B']);
    $productB = Product::factory()->create([
        'company_id' => $companyB->id,
        'slug' => 'app',
        'name' => 'App B',
        'inherits_from_parent' => true]);
    $sourceB = Source::factory()->create([
        'organisation_id' => $orgB->id,
        'company_id' => $companyB->id,
        'product_id' => $productB->id,
        'name' => 'source-b',
        'last_synced_commit' => 'bbb222']);
    $principalB = Principal::factory()->create([
        'organisation_id' => $orgB->id,
        'user_id' => $userB->id,
        'type' => 'person',
        'name' => $userB->name]);
    createBrainGrant([
        'principal_id' => $principalB->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $orgB->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted]);
    $keyB = app(CreateApiKeyAction::class)->execute(
        principal: $principalB,
        name: 'tenant-b',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $orgB->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted);

    $itemB = Item::factory()->create([
        'organisation_id' => $orgB->id,
        'company_id' => $companyB->id,
        'product_id' => $productB->id,
        'source_id' => $sourceB->id,
        'area' => 'rules',
        'title' => 'Tenant B secret',
        'path' => 'rules/b.md',
        'stable_key' => 'rules/b',
        'resolution_key' => 'brand.voice',
        'summary' => 'brand voice leaked across tenants',
        'visibility' => VisibilityEnum::Internal]);
    ItemSection::factory()->create([
        'item_id' => $itemB->id,
        'organisation_id' => $orgB->id,
        'company_id' => $companyB->id,
        'product_id' => $productB->id,
        'anchor' => 'body',
        'heading' => 'Body',
        'level' => 2,
        'position' => 0,
        'body' => 'brand voice leaked across tenants',
        'blocks' => [['type' => 'paragraph', 'text' => 'brand voice leaked across tenants']]]);

    return [
        'userA' => $userA,
        'orgA' => $orgA,
        'companyA' => $companyA,
        'productA' => $productA,
        'sourceA' => $sourceA,
        'principalA' => $principalA,
        'itemA' => $itemA,
        'keyA' => $keyA['key'],
        'plainA' => $keyA['plain'],
        'userB' => $userB,
        'orgB' => $orgB,
        'companyB' => $companyB,
        'productB' => $productB,
        'sourceB' => $sourceB,
        'principalB' => $principalB,
        'itemB' => $itemB,
        'keyB' => $keyB['key'],
        'plainB' => $keyB['plain']];
}

it('runs indexed listing conformance against the two-organisation agency', function (): void {
    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => true, 'ai.embeddings.dimensions' => 2]);
    Embeddings::fake(static fn (): array => [[1.0, 0.0]]);
    $seed = isolationSeed();
    app(PerimeterConformanceService::class)->assertGuardedUserGroupRelation($seed['userA']->groups());
    $writeKey = app(CreateApiKeyAction::class)->execute($seed['principalA'], 'Conformance', ScopeTypeEnum::Organisation, $seed['orgA']->id,
        RoleEnum::Owner, VisibilityEnum::Restricted, scopes: [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value], expiresAt: now()->addDay());
    $headers = ['Authorization' => 'Bearer '.$writeKey['plain']];
    $item = $seed['itemA'];
    $company = $seed['companyA'];
    $product = $seed['productA'];
    $source = $seed['sourceA'];
    $item->forceFill(['review_date' => now()->subDay()])->save();
    $section = app(BrainEmbeddingService::class)->embedSection($item->sections()->sole());
    $addListingRows = static function (Item $record, Principal $principal): array {
        $table = StructuredTable::factory()->create(['item_id' => $record->id]);
        $proposal = Proposal::factory()->create(['proposed_by_principal_id' => $principal->id, 'title' => $record->title]);
        $gap = GapReport::query()->create([
            'organisation_id' => $principal->organisation_id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $principal->organisation_id,
            'kind' => GapReportKindEnum::Missing, 'status' => GapReportStatusEnum::Open, 'reported_by_principal_id' => $principal->id,
            'summary' => $record->title, 'related' => []]);
        ItemChange::query()->create([
            'organisation_id' => $record->organisation_id, 'company_id' => $record->company_id, 'product_id' => $record->product_id,
            'source_id' => $record->source_id, 'item_id' => $record->id, 'kind' => ItemChangeKindEnum::Updated,
            'stable_key' => $record->stable_key, 'path' => $record->path, 'title' => $record->title, 'area' => $record->area,
            'visibility' => $record->visibility, 'status' => ItemStatusEnum::Active, 'changed_at' => '2026-11-15 09:00:00']);

        return [$table, $proposal, $gap];
    };
    [$table, $proposal, $gap] = $addListingRows($item, $seed['principalA']);
    $web = function (string $url) use ($seed): array {
        $response = $this->actingAs($seed['userA'])->get($url)->assertOk();
        $props = $response->inertiaProps();

        if ($url === route('dashboard')) {
            $response->assertInertia(function ($page) use (&$props): void {
                $page->loadDeferredProps('overview', function ($deferred) use (&$props): void {
                    $props = array_merge($props, $deferred->toArray()['props'] ?? []);
                });
            });
        }

        return $props;
    };
    $api = fn (string $path): array => $this->getJson('/api/v1/'.$path.(str_contains($path, '?') ? '&' : '?').'scope='.$seed['orgA']->id, $headers)->assertOk()->json();
    $mcp = fn (string $tool, array $arguments = []): array => $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]], [
            ...$headers, 'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25'])->assertOk()->json('result.structuredContent');
    $readResource = fn (string $uri): array => json_decode($this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read', 'params' => ['uri' => $uri]], [
            ...$headers, 'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25'])->assertOk()->json('result.contents.0.text'), true, flags: JSON_THROW_ON_ERROR);
    $exportPath = storage_path('framework/testing/access-export-'.uniqid());

    $adapters = [
        'web-explorer' => fn (): array => ['count' => $web(route('explorer.index'))['total']],
        'web-graph' => fn (): array => ['items' => array_column($web(route('graph'))['nodes'], 'id')],
        'web-dashboard' => fn (): array => ['count' => $web(route('dashboard'))['contentStats']['items_count']],
        'web-sources' => fn (): array => ['sources' => array_column($web(route('repositories.index'))['sources'], 'id')],
        'web-tables' => fn (): array => ['tables' => array_column($web(route('tables.index'))['tables'], 'id')],
        'web-clients' => fn (): array => ['clients' => array_column($web(route('clients.index'))['clients'], 'id')],
        'web-products' => fn (): array => ['products' => array_column($web(route('clients.products.index', $company))['products'], 'id')],
        'web-proposals' => fn (): array => ['proposals' => array_column($web(route('review.proposals.index'))['proposals'], 'id')],
        'web-gaps' => fn (): array => ['gaps' => array_column($web(route('review.gaps.index'))['gaps'], 'id')],
        'web-resolve' => fn (): array => ['items' => array_column($web(route('resolved', ['product' => $product->id]))['entries'], 'id')],
        'palette' => fn (): array => ['items' => collect($this->actingAs($seed['userA'])->getJson(route('search', ['query' => 'Tenant']))
            ->assertOk()->json('groups'))->firstWhere('type', 'items')['items'] ?? []],
        'rest-list' => fn (): array => ['items' => array_column($api('items')['items'], 'id')],
        'rest-scopes' => fn (): array => ['scopes' => array_column($api('scopes')['scopes'], 'scope_id')],
        'rest-proposals' => fn (): array => ['proposals' => array_column($api('proposals')['proposals'], 'id')],
        'rest-changes' => fn (): array => ['items' => array_column($api('changes?since=2026-11-01T00:00:00Z')['changes'], 'item')],
        'rest-graph' => fn (): array => ['items' => array_column($api('items/'.$item->id.'/neighbours')['nodes'], 'id')],
        'rest-search' => fn (): array => ['items' => array_values(array_unique(array_column($api('search?q=brand')['results'], 'id')))],
        'rest-similar' => fn (): array => ['sections' => array_column($api('similar?q=brand')['results'], 'section_id')],
        'rest-health' => fn (): array => ['items' => array_column($api('health/brain')['issues'], 'item')],
        'rest-context' => fn (): array => ['items' => array_values(array_unique(array_column($api('context?q=brand')['sections'], 'item')))],
        'rest-resolve' => fn (): array => ['titles' => array_column($api('products/'.$product->id.'/resolved')['entries'], 'title')],
        'mcp-catalog' => fn (): array => ['items' => array_column($readResource('instituta://catalog/page/first?status=active')['items'], 'id')],
        'mcp-map' => fn (): array => ['count' => array_sum(array_column($readResource('instituta://map')['areas'], 'count'))],
        'mcp-outline' => fn (): array => ['anchors' => array_column($readResource('instituta://items/'.$item->id.'/outline')['sections'], 'anchor')],
        'mcp-table' => fn (): array => ['table_key' => $readResource('instituta://items/'.$item->id.'/tables/'.rawurlencode($table->table_key))['table_key']],
        'mcp-read' => fn (): array => ['titles' => [$mcp('instituta_read', ['id' => $item->stable_key])['item']['title']]],
        'mcp-scopes' => fn (): array => ['scopes' => array_column($readResource('instituta://me')['scopes'], 'scope_id')],
        'mcp-proposals' => fn (): array => ['proposals' => array_column($readResource('instituta://proposals/page/first?status=open')['proposals'], 'id')],
        'mcp-changes' => fn (): array => ['items' => array_column($mcp('instituta_changes', ['since' => '2026-11-01T00:00:00Z'])['changes'], 'item')],
        'mcp-graph' => fn (): array => ['items' => array_column($readResource('instituta://items/'.$item->id.'/graph/1')['nodes'], 'id')],
        'mcp-search' => fn (): array => ['items' => array_values(array_unique(array_column($mcp('instituta_search', ['q' => 'brand'])['results'], 'id')))],
        'mcp-similar' => fn (): array => ['anchors' => array_column($mcp('instituta_search', ['q' => 'brand', 'mode' => 'semantic'])['results'], 'anchor')],
        'mcp-health' => fn (): array => ['items' => array_column($readResource('instituta://health')['issues'], 'item')],
        'mcp-context' => fn (): array => ['items' => array_values(array_unique(array_column($mcp('instituta_context', ['q' => 'brand'])['sections'], 'item')))],
        'mcp-resolve' => fn (): array => ['titles' => array_column($readResource('instituta://products/'.$product->id.'/resolved')['entries'], 'title')],
        'cli-export' => function () use ($company, $exportPath, $seed): array {
            putenv('INSTITUTA_API_KEY='.$seed['plainA']);
            try {
                $this->artisan('instituta:export', ['company' => $company->id, '--path' => $exportPath])->assertSuccessful();

                return ['items' => array_column(json_decode(File::get($exportPath.'/index.json'), true, flags: JSON_THROW_ON_ERROR)['items'], 'id')];
            } finally {
                putenv('INSTITUTA_API_KEY');
                File::deleteDirectory($exportPath);
            }
        }];
    $palette = $adapters['palette'];
    $adapters['palette'] = static fn (): array => ['items' => array_column($palette()['items'], 'id')];
    $oneItem = ['items' => [$item->id]];
    $oneTitle = ['titles' => ['Tenant A rules']];
    $expected = [
        'web-explorer' => ['count' => 1], 'web-graph' => $oneItem, 'web-dashboard' => ['count' => 1],
        'web-sources' => ['sources' => [$source->id]], 'web-tables' => ['tables' => [$table->id]],
        'web-clients' => ['clients' => [$company->id]], 'web-products' => ['products' => [$product->id]],
        'web-proposals' => ['proposals' => [$proposal->id]], 'web-gaps' => ['gaps' => [$gap->id]],
        'web-resolve' => $oneItem, 'palette' => ['items' => ['item:'.$item->id]],
        'rest-list' => $oneItem, 'rest-search' => $oneItem, 'rest-context' => $oneItem, 'rest-resolve' => $oneTitle,
        'rest-scopes' => ['scopes' => [$seed['orgA']->id]], 'rest-proposals' => ['proposals' => [$proposal->id]],
        'rest-changes' => $oneItem, 'rest-graph' => $oneItem,
        'rest-similar' => ['sections' => [$section->id]], 'rest-health' => $oneItem,
        'mcp-catalog' => $oneItem, 'mcp-map' => ['count' => 1], 'mcp-outline' => ['anchors' => ['body']],
        'mcp-table' => ['table_key' => $table->table_key], 'mcp-read' => $oneTitle, 'mcp-search' => $oneItem, 'mcp-context' => $oneItem, 'mcp-resolve' => $oneTitle,
        'mcp-scopes' => ['scopes' => [$seed['orgA']->id]], 'mcp-proposals' => ['proposals' => [$proposal->id]],
        'mcp-changes' => $oneItem, 'mcp-graph' => $oneItem,
        'mcp-similar' => ['anchors' => ['body']], 'mcp-health' => $oneItem,
        'cli-export' => $oneItem];

    app(PerimeterConformanceService::class)->assertHiddenRowsAreUnobservable(array_keys($expected), $adapters, $expected,
        function () use ($seed, $addListingRows): void {
            $hidden = Item::factory()->create(['source_id' => $seed['sourceB']->id, 'title' => 'Tenant B hidden brand',
                'path' => 'rules/hidden-brand.md', 'review_date' => now()->subDay()]);
            $section = ItemSection::factory()->create(['item_id' => $hidden->id, 'body' => 'brand voice belongs to the hidden organisation']);
            app(BrainEmbeddingService::class)->embedSection($section);
            $addListingRows($hidden, $seed['principalB']);
        });
});

it('does not disclose overlapping proposals outside the credential perimeter', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = isolationSeed();
    $item = $seed['itemA'];
    $key = app(CreateApiKeyAction::class)->execute(
        $seed['principalA'], 'Rules only', ScopeTypeEnum::Organisation, $seed['orgA']->id,
        RoleEnum::Owner, VisibilityEnum::Restricted, areas: ['rules'],
        scopes: [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value])['key']->fresh('principal');

    request()->attributes->set('instituta.api_key', $key);
    request()->attributes->set('instituta.perimeter', app(BrainRequestScopeService::class)->fromApiKey($key));

    $proposalAttributes = [
        'organisation_id' => $seed['orgA']->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $seed['orgA']->id,
        'source_id' => $item->source_id,
        'stable_key' => $item->stable_key,
        'proposed_by_principal_id' => $seed['principalA']->id,
        'status' => ProposalStatusEnum::Open];
    $visible = Proposal::factory()->create([...$proposalAttributes, 'area' => 'rules', 'path' => $item->path]);
    $propose = function () use ($item): array {
        $overlaps = [];

        HttpBrainServer::tool(InstitutaProposeTool::class, [
            'action' => 'update',
            'stable_key' => $item->stable_key,
            'title' => 'Clarify the brand rule',
            'path' => $item->path,
            'body' => '# Updated rule',
            'base_content_hash' => $item->content_hash])->assertOk()->assertStructuredContent(function (AssertableJson $response) use (&$overlaps): void {
                $overlaps = $response->toArray()['overlapping_open_proposals'];
                $response->etc();
            });

        Proposal::query()->where('title', 'Clarify the brand rule')->delete();

        return ['overlaps' => $overlaps];
    };
    $feedback = function () use ($seed): array {
        HttpBrainServer::tool(InstitutaFeedbackTool::class, [
            'kind' => 'missing', 'summary' => 'Looked up a missing rule',
            'related' => [['item' => $seed['itemB']->id]]])->assertHasErrors(['[not_found]']);

        return ['reports_created' => GapReport::query()->count()];
    };

    app(PerimeterConformanceService::class)->assertHiddenRowsAreUnobservable(
        ['mcp-propose', 'mcp-feedback'],
        ['mcp-propose' => $propose, 'mcp-feedback' => $feedback],
        ['mcp-propose' => ['overlaps' => [$visible->id]], 'mcp-feedback' => ['reports_created' => 0]],
        fn () => Proposal::factory()->create([...$proposalAttributes, 'area' => 'private', 'path' => 'private/rule.md']));
});

it('keeps brain UI lists and reads inside the session perimeter', function (): void {
    $seed = isolationSeed();

    $this->actingAs($seed['userA'])
        ->get(route('explorer.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('brain/explorer')
            ->where('total', 1)
            ->has('nodes', 1)
            ->where('nodes.0.children', []));

    $this->actingAs($seed['userA'])
        ->getJson(route('explorer.children', [
            'source_id' => $seed['itemA']->source_id,
            'folder' => '',
        ]))
        ->assertOk()
        ->assertJsonPath('children.0.name', 'rules');

    $this->actingAs($seed['userA'])
        ->getJson(route('explorer.children', [
            'source_id' => $seed['itemA']->source_id,
            'folder' => 'rules',
        ]))
        ->assertOk()
        ->assertJsonPath('children.0.name', 'Tenant A rules')
        ->assertJsonMissing(['name' => 'Tenant B secret']);

    $this->actingAs($seed['userA'])
        ->get(route('repositories.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('sources', 1)
            ->where('sources.0.name', 'source-a'));

    $this->actingAs($seed['userA'])
        ->get(route('explorer.show', ['item' => $seed['itemA']->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('item.title', 'Tenant A rules'));

    $this->actingAs($seed['userA'])
        ->get(route('explorer.show', ['item' => $seed['itemB']->id]))
        ->assertNotFound();

    $this->actingAs($seed['userA'])
        ->get(route('resolved', ['product' => $seed['productA']->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('entries', 1)
            ->where('entries.0.title', 'Tenant A rules'));

    $this->actingAs($seed['userA'])
        ->from(route('dashboard'))
        ->post(route('scope.update'), [
            'scope_type' => 'organisation',
            'scope_id' => $seed['orgB']->id])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHasErrors('scope_id');
});

it('keeps MCP list and get inside the API key perimeter', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = isolationSeed();
    $seed['keyA']->forceFill(['expires_at' => now()->addDay()])->save();

    $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read', 'params' => ['uri' => 'instituta://catalog/page/first']], [
            'Authorization' => 'Bearer '.$seed['plainA'], 'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25'])->assertOk()->assertSee($seed['itemA']->id)->assertDontSee($seed['itemB']->id);

    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($seed['keyA']->fresh('principal'));
    request()->attributes->set('instituta.api_key', $seed['keyA']);
    request()->attributes->set('instituta.perimeter', $perimeter);

    HttpBrainServer::tool(InstitutaReadTool::class, ['id' => $seed['itemB']->id])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json->where('item', null)->etc());
});

it('keeps REST list and get inside the API key perimeter', function (): void {
    $seed = isolationSeed();
    $auth = ['Authorization' => 'Bearer '.$seed['plainA']];

    $response = $this->getJson('/api/v1/items?scope='.$seed['orgA']->id, $auth)->assertOk();
    $ids = collect($response->json('items'))->pluck('id')->all();
    expect($ids)->toContain($seed['itemA']->id)
        ->and($ids)->not->toContain($seed['itemB']->id);

    $this->getJson('/api/v1/items/'.$seed['itemB']->id, $auth)->assertNotFound();
});

it('keeps search hits inside the API key perimeter', function (): void {
    skipUnlessKeywordSearchSupported();

    $seed = isolationSeed();
    request()->attributes->set('instituta.api_key', $seed['keyA']);
    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($seed['keyA']->fresh('principal'));
    $payload = app(IndexedContractService::class)->search(
        $perimeter,
        $seed['keyA'],
        'brand voice');

    $ids = collect($payload['results'])->pluck('id')->all();
    expect($ids)->toContain($seed['itemA']->id)
        ->and($ids)->not->toContain($seed['itemB']->id);
});

it('exports only the calling client subtree and never the other tenant', function (): void {
    $seed = isolationSeed();
    $dest = storage_path('framework/testing/exports/isolation-a');
    File::deleteDirectory($dest);

    request()->attributes->set('instituta.api_key', $seed['keyA']);
    $actor = app(BrainRequestScopeService::class)->fromApiKey($seed['keyA']->fresh('principal'));
    $result = app(ClientExportService::class)->export($seed['companyA'], $actor, $dest);
    $titles = collect(json_decode(File::get($dest.'/index.json'), true, 512, JSON_THROW_ON_ERROR)['items'])
        ->pluck('title')
        ->all();

    expect($result['manifest']['company']['id'])->toBe($seed['companyA']->id)
        ->and($result['manifest']['counts']['items'])->toBe(1)
        ->and($titles)->toBe(['Tenant A rules'])
        ->and($titles)->not->toContain('Tenant B secret');
});

it('keeps graph neighbours inside the API key perimeter', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = isolationSeed();

    $neighbourA = Item::factory()->create([
        'organisation_id' => $seed['orgA']->id,
        'company_id' => $seed['companyA']->id,
        'product_id' => $seed['productA']->id,
        'source_id' => $seed['sourceA']->id,
        'area' => 'notes',
        'title' => 'Tenant A neighbour',
        'path' => 'notes/a-neighbour.md',
        'stable_key' => 'notes/a-neighbour',
        'visibility' => VisibilityEnum::Internal]);

    ItemLink::factory()->create([
        'from_item_id' => $seed['itemA']->id,
        'to_item_id' => $neighbourA->id,
        'organisation_id' => $seed['orgA']->id,
        'company_id' => $seed['companyA']->id,
        'product_id' => $seed['productA']->id,
        'target' => $neighbourA->stable_key,
        'relation' => 'links_to']);
    // Cross-tenant edge must not leak through graph.
    ItemLink::factory()->create([
        'from_item_id' => $seed['itemA']->id,
        'to_item_id' => $seed['itemB']->id,
        'organisation_id' => $seed['orgA']->id,
        'company_id' => $seed['companyA']->id,
        'product_id' => $seed['productA']->id,
        'target' => $seed['itemB']->stable_key,
        'relation' => 'links_to']);

    request()->attributes->set('instituta.api_key', $seed['keyA']);
    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($seed['keyA']->fresh('principal'));
    $graph = app(IndexedContractService::class)->graph(
        $perimeter,
        $seed['keyA'],
        $seed['itemA']->id,
        1);
    $ids = collect($graph['nodes'])->pluck('id')->all();
    expect($ids)->toContain($seed['itemA']->id)
        ->and($ids)->toContain($neighbourA->id)
        ->and($ids)->not->toContain($seed['itemB']->id);

    $auth = ['Authorization' => 'Bearer '.$seed['plainA']];
    $rest = $this->getJson('/api/v1/items/'.$seed['itemA']->id.'/neighbours?depth=1', $auth)->assertOk();
    $restIds = collect($rest->json('nodes'))->pluck('id')->all();
    expect($restIds)->toContain($neighbourA->id)
        ->and($restIds)->not->toContain($seed['itemB']->id);

    $this->getJson('/api/v1/items/'.$seed['itemB']->id.'/neighbours?depth=1', $auth)
        ->assertOk()
        ->assertJsonPath('nodes', []);

    request()->attributes->set('instituta.api_key', $seed['keyA']);
    request()->attributes->set('instituta.perimeter', $perimeter);

    HttpBrainServer::resource(InstitutaItemGraphResource::class, ['reference' => $seed['itemA']->id, 'depth' => '1'])
        ->assertOk()
        ->assertSee([$seed['itemA']->id, $neighbourA->id])
        ->assertDontSee($seed['itemB']->id);
});

it('keeps the graph UI inside the session perimeter', function (): void {
    $seed = isolationSeed();

    $this->actingAs($seed['userA'])
        ->get(route('graph'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('brain/graph')
            ->where('nodes', fn ($nodes): bool => collect($nodes)->pluck('id')->contains($seed['itemA']->id)
                && ! collect($nodes)->pluck('id')->contains($seed['itemB']->id)));
});

it('keeps proposals UI inside the organisation perimeter', function (): void {
    $seed = isolationSeed();

    $proposalA = Proposal::factory()->create([
        'organisation_id' => $seed['orgA']->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $seed['orgA']->id,
        'proposed_by_principal_id' => $seed['principalA']->id,
        'title' => 'Tenant A proposal',
        'status' => ProposalStatusEnum::Open]);
    $proposalB = Proposal::factory()->create([
        'organisation_id' => $seed['orgB']->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $seed['orgB']->id,
        'proposed_by_principal_id' => $seed['principalB']->id,
        'title' => 'Tenant B proposal',
        'status' => ProposalStatusEnum::Open]);

    $this->actingAs($seed['userA'])
        ->get(route('review.proposals.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('brain/proposals')
            ->has('proposals', 1)
            ->where('proposals.0.title', 'Tenant A proposal'));

    $this->actingAs($seed['userA'])
        ->get(route('review.proposals.show', $proposalA->id))
        ->assertOk();

    $this->actingAs($seed['userA'])
        ->get(route('review.proposals.show', $proposalB->id))
        ->assertNotFound();
});

it('refuses denylist hits on name url and path when tokens are configured', function (): void {
    setIngestDenylist(['acme', 'globex', 'initech']);
    $guard = app(DenylistGuardService::class);

    expect(fn () => $guard->assertAllowed(name: 'Acme Docs'))->toThrow(DenylistHitException::class)
        ->and(fn () => $guard->assertAllowed(remoteUrl: 'https://github.com/example/GLOBEX-docs.git'))->toThrow(DenylistHitException::class)
        ->and(fn () => $guard->assertAllowed(localPath: '/tmp/initech-brain'))->toThrow(DenylistHitException::class);

    setIngestDenylist([]);

    $guard->assertAllowed(name: 'Acme Globex Initech Docs', remoteUrl: 'https://github.com/acme/globex.git', localPath: '/tmp/initech');
});
