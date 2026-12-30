<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Ai\Tools\BrainContextTool;
use App\Ai\Tools\ResolveProductTool;
use App\Ai\Tools\SearchBrainTool;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Brain\Support\TokenEstimator;
use App\Contracts\SearchIndexContract;
use App\Mcp\Servers\HttpBrainServer;
use App\Mcp\Tools\Http\InstitutaContextTool;
use App\Mcp\Tools\Http\InstitutaSearchTool;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Source;
use App\Services\BrainEmbeddingService;
use App\Services\BrainRequestScopeService;
use App\Services\BrainResolvedService;
use App\Services\IndexedContractService;
use App\Services\Search\UnsupportedSearchDriver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Tools\Request;
use Laravel\Mcp\Enums\ProtocolVersion;

function searchSeed(): array
{
    $org = Organisation::factory()->create();
    $company = Company::factory()->create(['organisation_id' => $org->id]);
    $product = Product::factory()->create(['company_id' => $company->id]);
    $source = Source::factory()->create([
        'organisation_id' => $org->id,
        'company_id' => $company->id,
        'product_id' => $product->id,
    ]);
    $principal = Principal::factory()->create(['organisation_id' => $org->id]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    $created = app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'search',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $org->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
    );

    return [
        'org' => $org,
        'company' => $company,
        'product' => $product,
        'source' => $source,
        'principal' => $principal,
        'key' => $created['key'],
        'plain' => $created['plain'],
    ];
}

function searchIndexItem(array $seed, string $title, string $body, string $path): Item
{
    $item = Item::factory()->create([
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']?->id,
        'product_id' => $seed['product']?->id,
        'source_id' => $seed['source']->id,
        'title' => $title,
        'summary' => $title,
        'visibility' => VisibilityEnum::Internal,
        'area' => 'rules',
        'path' => $path,
        'stable_key' => str_replace('.md', '', $path),
    ]);

    ItemSection::factory()->create([
        'item_id' => $item->id,
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']?->id,
        'product_id' => $seed['product']?->id,
        'anchor' => 'body',
        'heading' => 'Body',
        'level' => 2,
        'position' => 0,
        'body' => $body,
        'blocks' => [['type' => 'paragraph', 'text' => $body]],
    ]);

    return $item;
}

/**
 * Same-company products with matching content in both, so a credential bound to the
 * organisation can read either until the caller selects a product.
 */
function searchSiblingProducts(): array
{
    $seed = searchSeed();
    $sibling = Product::factory()->create(['company_id' => $seed['company']->id]);
    $siblingSource = Source::factory()->create([
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $sibling->id,
    ]);

    $selectedItem = searchIndexItem($seed, 'Selected product', 'Seasonal palette guidance', 'rules/selected.md');
    $siblingItem = searchIndexItem(
        [...$seed, 'product' => $sibling, 'source' => $siblingSource],
        'Sibling product',
        'Seasonal palette guidance with sibling details',
        'rules/sibling.md',
    );
    $selectedItem->update(['resolution_key' => 'rules.selected']);
    $siblingItem->update(['resolution_key' => 'rules.sibling']);

    return [...$seed, 'selectedItem' => $selectedItem, 'siblingItem' => $siblingItem];
}

it('limits REST keyword search and context to the requested product', function (): void {
    $seed = searchSiblingProducts();
    $headers = ['Authorization' => 'Bearer '.$seed['plain']];
    $query = ['scope' => $seed['org']->id, 'q' => 'seasonal palette'];

    $unscoped = $this->getJson('/api/v1/search?'.http_build_query($query), $headers)->assertOk();
    expect(array_column($unscoped->json('results'), 'id'))->toContain($seed['selectedItem']->id, $seed['siblingItem']->id);

    $selectedQuery = [...$query, 'product_id' => $seed['product']->id];
    $search = $this->getJson('/api/v1/search?'.http_build_query($selectedQuery), $headers)->assertOk();
    expect(array_column($search->json('results'), 'id'))->toBe([$seed['selectedItem']->id]);

    $this->getJson('/api/v1/context?'.http_build_query($selectedQuery), $headers)
        ->assertOk()
        ->assertJsonCount(1, 'resolved')
        ->assertJsonPath('resolved.0.resolution_key', 'rules.selected')
        ->assertJsonCount(1, 'sections')
        ->assertJsonPath('sections.0.item', $seed['selectedItem']->id)
        ->assertJsonPath('omitted', []);

    $siblingItemPath = $seed['siblingItem']->path;
    $this->getJson('/api/v1/products/'.$seed['product']->id.'/resolved', $headers)
        ->assertOk()
        ->assertJsonCount(1, 'entries')
        ->assertJsonPath('entries.0.resolution_key', 'rules.selected')
        ->assertDontSee($siblingItemPath);
});

it('limits MCP search, context and product resolution to the requested product', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $seed = searchSiblingProducts();
    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($seed['key']->fresh('principal'));
    request()->attributes->set('instituta.api_key', $seed['key']);
    request()->attributes->set('instituta.perimeter', $perimeter);
    $productArguments = ['product_id' => $seed['product']->id];
    $searchArguments = [...$productArguments, 'q' => 'seasonal palette'];

    HttpBrainServer::tool(InstitutaSearchTool::class, $searchArguments)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->has('results', 1)
            ->where('results.0.id', $seed['selectedItem']->id)
            ->etc());
    HttpBrainServer::tool(InstitutaContextTool::class, $searchArguments)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->has('sections', 1)
            ->where('sections.0.item', $seed['selectedItem']->id)
            ->where('omitted', [])
            ->etc());
    $headers = ['Authorization' => 'Bearer '.$seed['plain'], 'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25'];
    $uri = 'instituta://products/'.$seed['product']->id.'/resolved';
    $link = $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'prompts/get',
        'params' => ['name' => 'instituta_product_context', 'arguments' => $productArguments],
    ], $headers)->assertOk()
        ->assertJsonPath('result.messages.1.content.type', 'resource_link')
        ->assertJsonPath('result.messages.1.content.uri', $uri)
        ->assertDontSee(['rules.selected', 'rules.sibling'])
        ->json('result.messages.1.content.uri');
    $resource = $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/read', 'params' => ['uri' => $link],
    ], $headers)->assertOk()->json('result.contents.0.text');
    $resourceEntries = json_decode($resource, true, flags: JSON_THROW_ON_ERROR)['entries'];
    expect(array_column($resourceEntries, 'resolution_key'))->toBe(['rules.selected']);

    $context = json_decode((new BrainContextTool($perimeter))->handle(new Request($searchArguments)), true);
    $search = json_decode((new SearchBrainTool($perimeter))->handle(new Request($searchArguments)), true);
    $resolved = json_decode((new ResolveProductTool($perimeter))->handle(new Request($productArguments)), true);
    expect(array_column($context['sections'], 'item'))->toBe([$seed['selectedItem']->id])
        ->and(array_column($search['results'], 'id'))->toBe([$seed['selectedItem']->id])
        ->and(array_column($resolved['entries'], 'resolution_key'))->toBe(['rules.selected']);
});

it('resolves four thousand live entries with one perimeter select per layer', function (): void {
    $seed = searchSeed();
    $seed['product']->update(['inherits_from_parent' => false]);
    $attributes = Item::factory()->make([
        'organisation_id' => $seed['org']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'source_id' => $seed['source']->id,
    ])->getAttributes();
    $entryCount = 4000;

    foreach (array_chunk(range(1, $entryCount + 1), 100) as $batch) {
        DB::table('items')->insert(array_map(static function (int $number) use ($attributes, $entryCount): array {
            $suffix = sprintf('%04d', $number);

            return [
                ...$attributes,
                'id' => Str::uuid()->toString(),
                'path' => "rules/{$suffix}.md",
                'stable_key' => "rules/{$suffix}",
                'resolution_key' => $number > $entryCount ? 'rules.0001' : "rules.{$suffix}",
            ];
        }, $batch));
    }

    $connection = DB::connection();
    if ($connection->getDriverName() === 'pgsql') {
        // The freshly filled fixture is still uncommitted, so autovacuum cannot sample it.
        $connection->statement('ANALYZE items');
    }

    $connection->enableQueryLog();

    try {
        $this->getJson('/api/v1/products/'.$seed['product']->id.'/resolved', ['Authorization' => 'Bearer '.$seed['plain']])
            ->assertOk()
            ->assertJsonCount($entryCount, 'entries')
            ->assertJsonPath('entries.0.resolution_key', 'rules.0001')
            ->assertJsonPath('entries.0.origin.path', 'rules/4001.md');

        $resolvedQueries = array_filter(array_column($connection->getQueryLog(), 'query'),
            static fn (string $sql): bool => str_starts_with($sql, 'select ') && str_contains($sql, 'resolution_key'));
        expect($resolvedQueries)->toHaveCount(1);
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }
});

/**
 * @param  array{org: Organisation, company: Company}  $seed
 * @return list<string> Item IDs of the parent rules, for checking context sections.
 */
function searchInheritedRules(array $seed): array
{
    $itemIds = [];

    foreach (['company' => $seed['company'], 'organisation' => null] as $layer => $company) {
        $source = Source::factory()->create([
            'organisation_id' => $seed['org']->id,
            'company_id' => $company?->id,
        ]);
        $item = searchIndexItem(
            [...$seed, 'company' => $company, 'product' => null, 'source' => $source],
            ucfirst($layer).' guidance',
            "Seasonal palette guidance for the whole {$layer}",
            "rules/{$layer}.md",
        );
        $item->update(['resolution_key' => "rules.{$layer}"]);
        $itemIds[] = $item->id;
    }

    return $itemIds;
}

/**
 * @param  array{principal: Principal, product: Product, company: Company}  $seed
 * @return array{key: ApiKey, plain: string}
 */
function searchChildScopeKey(array $seed, ScopeTypeEnum $scopeType): array
{
    return app(CreateApiKeyAction::class)->execute(
        principal: $seed['principal'],
        name: 'scoped reader',
        scopeType: $scopeType,
        scopeId: $seed[$scopeType->value]->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
    );
}

it('resolves only the rules covered by the requested child scope key', function (ScopeTypeEnum $scopeType, array $expected): void {
    $seed = searchSiblingProducts();
    searchInheritedRules($seed);
    $headers = ['Authorization' => 'Bearer '.searchChildScopeKey($seed, $scopeType)['plain']];

    $entries = $this->getJson('/api/v1/products/'.$seed['product']->id.'/resolved', $headers)
        ->assertOk()
        ->json('entries');

    expect(array_column($entries, 'resolution_key'))
        ->toEqualCanonicalizing($expected);
})->with([
    'product with explicit inheritance' => [ScopeTypeEnum::Product, ['rules.selected', 'rules.company', 'rules.organisation']],
    'company subtree' => [ScopeTypeEnum::Company, ['rules.selected', 'rules.company']],
]);

it('resolves the same rules in the UI agent view and API for a product perimeter', function (): void {
    $seed = searchSiblingProducts();
    searchInheritedRules($seed);
    $productKey = searchChildScopeKey($seed, ScopeTypeEnum::Product)['key'];
    request()->attributes->set('instituta.api_key', $productKey);
    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($productKey->fresh('principal'));
    $productId = $seed['product']->id;

    $uiEntries = app(BrainResolvedService::class)->resolve($perimeter, $productId)['entries'];
    $apiEntries = app(IndexedContractService::class)->resolve($perimeter, null, $productId)['entries'];

    expect(array_column($apiEntries, 'resolution_key'))
        ->toEqualCanonicalizing(array_column($uiEntries, 'resolution_key'));
});

it('resolves inherited rules in context and keeps matching sections inside the credential perimeter', function (): void {
    $seed = searchSiblingProducts();
    $inheritedItemIds = searchInheritedRules($seed);

    $query = ['q' => 'seasonal palette', 'product_id' => $seed['product']->id];
    $headers = ['Authorization' => 'Bearer '.$seed['plain']];
    $organisationContext = $this->getJson('/api/v1/context?'.http_build_query([
        ...$query,
        'scope' => $seed['org']->id,
    ]), $headers)->assertOk();
    expect(array_column($organisationContext->json('sections'), 'item'))
        ->toEqualCanonicalizing([$seed['selectedItem']->id, ...$inheritedItemIds]);
    expect(array_column($organisationContext->json('resolved'), 'resolution_key'))
        ->toEqualCanonicalizing(['rules.selected', 'rules.company', 'rules.organisation']);

    $productKey = searchChildScopeKey($seed, ScopeTypeEnum::Product);

    $productContext = $this->getJson('/api/v1/context?'.http_build_query([
        ...$query,
        'scope' => $seed['product']->id,
    ]), ['Authorization' => 'Bearer '.$productKey['plain']])->assertOk()
        ->assertJsonCount(1, 'sections')
        ->assertJsonPath('sections.0.item', $seed['selectedItem']->id);
    expect(array_column($productContext->json('resolved'), 'resolution_key'))
        ->toEqualCanonicalizing(['rules.selected', 'rules.company', 'rules.organisation']);

    $seed['product']->update(['inherits_from_parent' => false]);

    $this->getJson('/api/v1/context?'.http_build_query([
        ...$query,
        'scope' => $seed['org']->id,
    ]), $headers)->assertOk()
        ->assertJsonCount(1, 'sections')
        ->assertJsonPath('sections.0.item', $seed['selectedItem']->id)
        ->assertJsonCount(1, 'resolved')
        ->assertJsonPath('resolved.0.resolution_key', 'rules.selected');
});

it('returns no matches for a requested product outside the key perimeter or unknown to the index', function (): void {
    $seed = searchSiblingProducts();
    $foreignProduct = Product::factory()->create();
    $headers = ['Authorization' => 'Bearer '.$seed['plain']];
    $query = ['scope' => $seed['org']->id, 'q' => 'seasonal palette'];

    foreach ([$foreignProduct->id, (string) str()->uuid(), 'invalid-product'] as $productId) {
        $selection = http_build_query([...$query, 'product_id' => $productId]);

        $this->getJson('/api/v1/search?'.$selection, $headers)->assertOk()->assertJsonPath('results', []);
        $this->getJson('/api/v1/context?'.$selection, $headers)->assertOk()
            ->assertJsonPath('resolved', [])
            ->assertJsonPath('sections', [])
            ->assertJsonPath('omitted', []);
    }
});

it('filters semantic candidates by product and key restrictions before ranking and limiting', function (): void {
    config(['ai.embeddings.enabled' => true, 'ai.embeddings.dimensions' => 2]);
    Embeddings::fake([[[0.0, 1.0]], [[1.0, 0.0]], [[1.0, 0.0]], [[1.0, 0.0]]]);

    $seed = searchSiblingProducts();
    $excludedItem = searchIndexItem($seed, 'Excluded by key', 'Internal seasonal palette', 'rules/private/excluded.md');
    $restrictedKey = app(CreateApiKeyAction::class)->execute(
        principal: $seed['principal'],
        name: 'restricted search',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $seed['org']->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
        pathPrefixes: ['rules/selected.md', 'rules/sibling.md'],
    );
    $embeddings = app(BrainEmbeddingService::class);
    foreach ([$seed['selectedItem'], $seed['siblingItem'], $excludedItem] as $item) {
        $embeddings->embedSection($item->sections()->sole());
    }

    $query = http_build_query([
        'scope' => $seed['org']->id,
        'product_id' => $seed['product']->id,
        'q' => 'seasonal palette',
        'mode' => 'semantic',
        'limit' => 1,
    ]);

    $this->getJson('/api/v1/search?'.$query, ['Authorization' => 'Bearer '.$restrictedKey['plain']])
        ->assertOk()
        ->assertJsonPath('mode', 'semantic')
        ->assertJsonCount(1, 'results')
        ->assertJsonPath('results.0.id', $seed['selectedItem']->id);
});

it('ranks matching items inside the perimeter on the active driver', function (): void {
    skipUnlessKeywordSearchSupported();

    $seed = searchSeed();
    $hit = searchIndexItem($seed, 'Brand voice', 'Use a calm teal brand voice in every product.', 'rules/brand.md');
    searchIndexItem($seed, 'Queue workers', 'Horizon queues and failed jobs.', 'rules/queues.md');
    $credential = app(CreateApiKeyAction::class)->execute(
        principal: $seed['principal'],
        name: 'internal search',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $seed['org']->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Internal,
    )['key'];
    request()->attributes->set('instituta.api_key', $credential);
    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($credential->fresh('principal'));
    $contract = app(IndexedContractService::class);
    $before = $contract->search($perimeter, $credential, 'brand voice');

    $private = searchIndexItem($seed, 'Brand voice archive', str_repeat('brand voice archive ', 400), 'rules/internal-only.md');
    $private->update(['visibility' => VisibilityEnum::Restricted]);

    $orgB = Organisation::factory()->create();
    $sourceB = Source::factory()->create(['organisation_id' => $orgB->id]);
    $foreign = Item::factory()->create([
        'organisation_id' => $orgB->id,
        'source_id' => $sourceB->id,
        'title' => 'Foreign brand',
        'summary' => 'brand secret',
        'path' => 'rules/foreign-brand.md',
        'stable_key' => 'rules/foreign-brand',
        'visibility' => VisibilityEnum::Internal,
    ]);
    ItemSection::factory()->create([
        'item_id' => $foreign->id,
        'organisation_id' => $orgB->id,
        'anchor' => 'body',
        'heading' => 'Body',
        'body' => 'brand voice leaked across tenants',
    ]);

    $payload = $contract->search($perimeter, $credential, 'brand voice');

    $ids = collect($payload['results'])->pluck('id')->all();
    expect($ids)->toContain($hit->id)
        ->and($ids)->not->toContain($foreign->id, $private->id)
        ->and($payload['results'][0]['snippet'])->not->toBe('')
        ->and($payload['results'])->toBe($before['results']);
});

it('returns MySQL search snippets and context for matching megabyte sections', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This regression exercises the MySQL keyword driver.');
    }

    $seed = searchSeed();
    $body = " \t\n\r\x0Bword é漢 ".str_repeat('word ', 250_000);
    $item = searchIndexItem($seed, 'Large section', $body, 'rules/large.md');
    $item->sections()->update(['token_estimate' => TokenEstimator::forText($body)]);
    $headers = ['Authorization' => 'Bearer '.$seed['plain']];
    $query = http_build_query(['scope' => $seed['org']->id, 'q' => 'word']);

    $this->getJson('/api/v1/search?'.$query, $headers)
        ->assertOk()
        ->assertJsonPath('results.0.id', $item->id)
        ->assertJsonPath('results.0.snippet', mb_substr(trim($body), 0, 160));

    $this->getJson('/api/v1/context?'.$query, $headers)
        ->assertOk()
        ->assertJsonPath('omitted.0.item', $item->id)
        ->assertJsonPath('omitted.0.anchor', 'body');
});

it('materializes MySQL live search authorisation before ranking sections', function (): void {
    $connection = DB::connection();

    if ($connection->getDriverName() !== 'mysql') {
        $this->markTestSkipped('This regression exercises the MySQL ranking plan.');
    }

    $seed = searchSeed();
    $item = searchIndexItem($seed, 'Brand guidance', 'Use the brand voice.', 'rules/brand.md');
    $headers = ['Authorization' => 'Bearer '.$seed['plain']];
    $query = http_build_query(['scope' => $seed['org']->id, 'q' => 'brand']);
    $connection->enableQueryLog();

    try {
        $this->getJson('/api/v1/search?'.$query, $headers)
            ->assertOk()->assertJsonPath('results.0.id', $item->id);
        $ranking = collect($connection->getQueryLog())->first(fn (array $entry): bool => str_contains($entry['query'], 'ranked_sections'));
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    // DISTINCT keeps MySQL from merging the authorized-key relation into a per-item scan.
    expect($ranking['query'])->toContain('select distinct `record_key`, `boundary_key`');
});

it('ranks MySQL phrase prefixes in a single window over materialized section features', function (): void {
    $connection = DB::connection();
    if ($connection->getDriverName() !== 'mysql') {
        $this->markTestSkipped('This regression exercises the MySQL ranking plan.');
    }

    $seed = searchSeed();
    $ascii = searchIndexItem($seed, 'ASCII note', "QUASAR,\n--  reflectors.", 'rules/ascii.md');
    $unicode = searchIndexItem($seed, 'Unicode note', 'Équipe: quasar…reflectors.', 'rules/unicode.md');
    $separated = searchIndexItem($seed, 'Separated note', 'quasar_reflector then quasar and reflector.', 'rules/separated.md');
    $query = http_build_query(['scope' => $seed['org']->id, 'q' => 'quasar reflector']);
    $connection->enableQueryLog();

    try {
        $response = $this->getJson('/api/v1/search?'.$query, ['Authorization' => 'Bearer '.$seed['plain']])->assertOk();
        $ranking = collect($connection->getQueryLog())->first(fn (array $entry): bool => str_contains($entry['query'], 'ranked_sections'));
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    $scores = array_column($response->json('results'), 'score', 'id');
    expect($scores)->toHaveCount(3);
    expect($scores[$ascii->id])->toBe(round(2 * (1.5 + log(4 / 3)), 6))
        ->and($scores[$unicode->id])->toBe($scores[$ascii->id])
        ->and($scores[$separated->id])->toBe(1.6667);

    $plan = $connection->selectOne('EXPLAIN FORMAT=TREE '.$ranking['query'], $ranking['bindings']);
    expect(substr_count($plan->EXPLAIN, 'Window aggregate'))->toBe(1);
    expect($plan->EXPLAIN)->toContain('Table scan on keyword_features');
});

it('ranks MySQL prefixes without timing out on megabyte sections that miss a term', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This regression exercises the MySQL keyword driver.');
    }

    $seed = searchSeed();
    $ascii = searchIndexItem($seed, 'ASCII section', 'CANARY, '.str_repeat('repeat ', 225_000), 'rules/ascii.md');
    $unicode = searchIndexItem($seed, 'Unicode section', 'Kelvin_guide — canaries and Äpfel.', 'rules/unicode.md');
    searchIndexItem($seed, 'Infixes', 'subcanary x_kelvin_guide', 'rules/infixes.md');
    $headers = ['Authorization' => 'Bearer '.$seed['plain']];
    $query = http_build_query(['scope' => $seed['org']->id, 'q' => 'canar kelvin_g missing']);

    // Two terms and two adjacent phrases plus the unmatched term make five probes.
    $this->getJson('/api/v1/search?'.$query, $headers)
        ->assertOk()
        ->assertJsonCount(2, 'results')
        ->assertJsonPath('results.0.id', $unicode->id)
        ->assertJsonPath('results.0.score', round((1 + log(4 / 3) + log(4 / 2)) * (1 + 2 / 5), 6))
        ->assertJsonPath('results.1.id', $ascii->id)
        ->assertJsonPath('results.1.score', round((0.5 + log(4 / 3)) * (1 + 1 / 5), 6));

    $unicodeQuery = http_build_query(['scope' => $seed['org']->id, 'q' => 'äpf']);
    $this->getJson('/api/v1/search?'.$unicodeQuery, $headers)
        ->assertOk()
        ->assertJsonCount(1, 'results')
        ->assertJsonPath('results.0.id', $unicode->id);
});

it('refuses search on unsupported drivers', function (): void {
    $this->app->bind(SearchIndexContract::class, fn (): SearchIndexContract => new UnsupportedSearchDriver);

    $seed = searchSeed();
    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($seed['key']->fresh('principal'));

    expect(fn () => app(IndexedContractService::class)->search(
        $perimeter,
        $seed['key'],
        'brand',
    ))->toThrow(RuntimeException::class, 'search driver not supported');
});

it('returns 501 on REST when the search driver is unsupported', function (): void {
    $this->app->bind(SearchIndexContract::class, fn (): SearchIndexContract => new UnsupportedSearchDriver);

    $seed = searchSeed();

    $this->getJson(
        '/api/v1/search?scope='.$seed['org']->id.'&q=brand',
        ['Authorization' => 'Bearer '.$seed['plain']],
    )->assertStatus(501)
        ->assertJsonPath('message', 'search driver not supported');
});
