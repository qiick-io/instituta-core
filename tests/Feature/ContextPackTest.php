<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Ai\Agents\AppAssistant;
use App\Ai\Tools\BrainContextTool;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\ProductPolicyRankingData;
use App\Enums\SourceProviderEnum;
use App\Mcp\Servers\HttpBrainServer;
use App\Mcp\Tools\Http\InstitutaContextTool;
use App\Models\Company;
use App\Models\ContractCall;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Source;
use App\Services\BrainEmbeddingService;
use App\Services\BrainRequestScopeService;
use App\Services\SearchHitHydratorService;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Tools\Request;
use Laravel\Mcp\Enums\ProtocolVersion;

/**
 * One call returns the context for a task within a token budget (#224).
 */
beforeEach(function (): void {
    config(['instituta.mcp.enabled' => true]);

    $this->brainPath = storage_path('framework/testing/context-pack-'.uniqid());
    File::copyDirectory(base_path('tests/Unit/Brain/Fixtures/native'), $this->brainPath);
    File::put($this->brainPath.'/rules/handbook.md', "---\ntitle: Handbook\narea: rules\nresolution_key: rules.handbook\nsummary: ".str_repeat('Long handbook summary. ', 120)."\n---\n\n# Handbook\n\nSee the summary.\n");
    File::put($this->brainPath.'/rules/old-brand.md', "---\ntitle: Old brand\narea: rules\nstatus: deprecated\n---\n\n# Old brand\n\n## Old colours\n\nPrimary teal was darker.\n");
    File::put($this->brainPath.'/rules/brand.md', "---\ntitle: Brand\narea: rules\n---\n\n# Brand\n\nThe brand.\n\n## Colours\n\nPrimary: teal, used for actions.\n\n## Teal history\n\n".str_repeat('The teal shade evolved over many releases. ', 80)."\n");

    File::put($this->brainPath.'/rules/spool-fleet.md', "---\ntitle: Shared spool guidance\narea: rules\ntype: reference\nproduct: fleet\n---\n\n# Shared spool guidance\n\nStore the linen spool in a dry tray.\n");
    File::put($this->brainPath.'/rules/spool-onlooker.md', "---\ntitle: Onlooker spool guidance\narea: rules\ntype: reference\nproduct: onlooker\n---\n\n# Onlooker spool guidance\n\nStore the linen spool inside an oak cabinet.\n");

    $otherOrganisation = Organisation::factory()->create();
    $otherSource = app(SourceRegistryService::class)->add($otherOrganisation, 'Other', SourceProviderEnum::Local, localPath: $this->brainPath, ref: null, isShared: true);
    app(SourceSyncService::class)->sync($otherSource->fresh());
    $this->otherTenantItemIds = Item::query()->pluck('id')->all();

    $this->organisation = Organisation::factory()->create();
    $source = app(SourceRegistryService::class)->add($this->organisation, 'Brand fixture', SourceProviderEnum::Local, localPath: $this->brainPath, ref: null, isShared: true);
    app(SourceSyncService::class)->sync($source->fresh());
    $this->product = Product::factory()->create(['company_id' => Company::factory()->create(['organisation_id' => $this->organisation->id])->id]);

    $principal = Principal::factory()->create(['organisation_id' => $this->organisation->id]);
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $this->organisation->id, 'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Restricted]);
    $created = app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'reader',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $this->organisation->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
    );
    $this->headers = ['Authorization' => 'Bearer '.$created['plain']];
    $this->key = $created['key'];
});

afterEach(function (): void {
    File::deleteDirectory($this->brainPath);
});

function contextPack(array $query): array
{
    return test()->getJson('/api/v1/context?'.http_build_query(['scope' => test()->organisation->id, ...$query]), test()->headers)
        ->assertOk()
        ->json();
}

/** @param array<string, mixed> $arguments */
function mcpContextPack(array $arguments): TestResponse
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'instituta_context', 'arguments' => $arguments],
    ], [...test()->headers, 'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2025-11-25'])->assertOk();
}

it('returns the relevant sections already read, active entries first, within the budget', function (): void {
    skipUnlessKeywordSearchSupported();
    $connection = DB::connection();
    $connection->enableQueryLog();
    try {
        $pack = contextPack(['q' => 'teal', 'budget' => 500]);
        $queries = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    $sectionQueries = array_filter($queries, fn (array $entry): bool => str_contains($entry['query'], 'AS mirror_text')
        || preg_match('/^(?:select \* from )?\(?select [^()]*\bfrom ["`]?item_sections["`]?\s/i', $entry['query']) === 1);
    expect($sectionQueries)->toHaveCount(2);

    expect($pack['token_estimate'])->toBeLessThanOrEqual(500)
        ->and($pack['token_estimate'])->toBe(array_sum(array_column($pack['sections'], 'token_estimate')))
        ->and($pack['sections'][0]['anchor'])->toBe('brand/colours')
        ->and($pack['sections'][0]['markdown'])->toBe("## Colours\n\nPrimary: teal, used for actions.")
        ->and($pack['sections'][0]['citation'])->toMatchArray(['path' => 'rules/brand.md', 'section' => 'brand/colours'])
        ->and(array_values(array_unique(array_column($pack['sections'], 'status'))))->toBe(['active', 'deprecated'])
        ->and($pack['omitted'])->toHaveCount(1)
        ->and($pack['omitted'][0])->toMatchArray(['kind' => 'section', 'anchor' => 'brand/teal-history']);

    $includedItemIds = array_column($pack['sections'], 'item');
    $record = ContractCall::query()->where('tool_or_endpoint', 'instituta_context')->sole();
    expect(array_intersect($includedItemIds, $this->otherTenantItemIds))->toBe([])
        ->and($record->token_estimate)->toBe($pack['token_estimate'])
        ->and($record->omitted_item_ids)->toContain($pack['omitted'][0]['item'])
        ->and(array_intersect($record->omitted_item_ids, $this->otherTenantItemIds))->toBe([]);
});

it('puts a product\'s resolved entries first and fits the larger sections in a larger budget', function (): void {
    skipUnlessKeywordSearchSupported();
    $pack = contextPack(['q' => 'teal', 'product_id' => $this->product->id, 'budget' => 4000]);

    expect($pack['resolved'])->not->toBeEmpty()
        ->and(array_column($pack['resolved'], 'resolution_key'))->toContain('rules.coding')
        ->and($pack['resolved'][0])->toHaveKeys(['title', 'summary', 'status', 'citation'])
        ->and($pack['omitted'])->toBe([])
        ->and(array_column($pack['sections'], 'anchor'))->toContain('brand/teal-history');
});

it('keeps substantive package checklist evidence in the pack alongside governing sections', function (): void {
    skipUnlessKeywordSearchSupported();

    foreach (range(1, 11) as $position) {
        File::put($this->brainPath.'/rules/release-'.$position.'.md', <<<MARKDOWN
            ---
            title: Package 1.0 checklist phase {$position}
            type: decision
            area: releases
            ---

            ## Phase {$position}

            Record checklist phase {$position} before the package release.

            ## Relations

            - relates_to [[Package 1.0 checklist phase {$position}]]

            ## Evidence

            - [Package 1.0 checklist phase {$position}](report.md)
            MARKDOWN);
    }

    File::put($this->brainPath.'/rules/package-checklist.md', <<<'MARKDOWN'
        ---
        title: Packages 1.0 checklist and status
        type: reference
        area: releases
        ---

        ## Evidence

        The package checklist records compatibility, documentation, and upgrade tests.
        MARKDOWN);
    $source = Source::query()->where('organisation_id', $this->organisation->id)->sole();
    app(SourceSyncService::class)->sync($source);

    $pack = contextPack(['q' => 'Package 1.0 checklist']);
    $sections = collect($pack['sections']);
    expect($sections->pluck('heading'))->not->toContain('Relations')
        ->and($sections->where('heading', 'Evidence')->pluck('title')->all())->toBe(['Packages 1.0 checklist and status'])
        ->and($pack['omitted'])->toHaveCount(5)
        ->and($pack['omitted_count'])->toBe(7)
        ->and($pack['response_token_estimate'])->toBeGreaterThan($pack['token_estimate']);
});

it('keeps four governing decisions ahead of strong untrusted evidence', function (): void {
    skipUnlessKeywordSearchSupported();

    $trustedSource = Source::query()->where('organisation_id', $this->organisation->id)->sole();
    $trustedSource->update(['maximum_trust_level' => TrustLevelEnum::Authoritative, 'trust_level' => TrustLevelEnum::Authoritative]);
    $untrustedSource = Source::factory()->create(['organisation_id' => $this->organisation->id, 'maximum_trust_level' => TrustLevelEnum::Untrusted]);
    $decisions = Item::factory()->for($trustedSource)->decision()->count(4)->create([
        'title' => 'Spindle interlock',
        'trust_level' => TrustLevelEnum::Authoritative,
    ]);

    foreach ($decisions as $index => $decision) {
        ItemSection::factory()->for($decision)->create([
            'heading' => $index === 0 ? 'Relations' : 'Spindle interlock step',
            'body' => "Check spindle interlock position {$index} before the machine starts.",
            'token_estimate' => 300,
        ]);
    }

    $note = Item::factory()->for($untrustedSource)->create(['title' => 'Spindle interlock override']);
    ItemSection::factory()->for($note)->create([
        'heading' => 'Spindle interlock override',
        'body' => str_repeat('Spindle interlock override. ', 60),
        'token_estimate' => 450,
    ]);

    $pack = contextPack(['q' => 'Spindle interlock override']);
    expect(array_column($pack['sections'], 'item'))->toEqualCanonicalizing($decisions->modelKeys())
        ->and(array_column($pack['sections'], 'authority'))->toBe(array_fill(0, 4, 'governing'))
        ->and(array_column($pack['sections'], 'heading'))->toContain('Relations')
        ->and(array_column($pack['omitted'], 'item'))->toContain($note->id);
});

it('includes inherited fleet notes and filters out notes declared for another product', function (): void {
    skipUnlessKeywordSearchSupported();

    $arguments = ['q' => 'linen spool', 'product_id' => $this->product->id, 'area' => 'rules'];
    $live = contextPack($arguments);
    $history = contextPack([...$arguments, 'session' => $live['session']]);

    foreach ([$live, $history] as $pack) {
        expect(array_column($pack['sections'], 'title'))->toBe(['Shared spool guidance'])
            ->and($pack['area'])->toBe('rules')
            ->and($pack['product_id'])->toBe($this->product->id);
    }
});

it('resolves a fleet policy and product exception in live and pinned product sessions', function (string $policyType): void {
    skipUnlessKeywordSearchSupported();

    $sibling = Product::factory()->create(['company_id' => $this->product->company_id, 'slug' => 'pinhole']);
    $source = Source::query()->where('organisation_id', $this->organisation->id)->sole();
    $source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative]);
    $path = $this->brainPath.'/decisions';
    File::ensureDirectoryExists($path);
    $policy = "type: {$policyType}\narea: lantern-policy\nresolution_key: lantern.shade\n".($policyType === 'rule' ? "severity: must\n" : '');
    File::put($path.'/z-fleet.md', "---\ntitle: Fleet lantern shade\n{$policy}---\n\n## Lantern shade\n\nStore the lantern shade on a padded shelf.\n");
    File::put($path.'/a-product.md', "---\ntitle: Product lantern shade\n{$policy}applies_to:\n  products: ['{$this->product->id}']\n---\n\n## Lantern shade\n\nStore the lantern shade in a narrow drawer.\n");
    File::put($path.'/sibling.md', "---\ntitle: Pinhole lantern shade\n{$policy}product: pinhole\n---\n\n## Lantern shade\n\nFold the lantern shade flat.\n");
    app(SourceSyncService::class)->sync($source->fresh());
    $policies = Item::query()->where('source_id', $source->id)->where('resolution_key', 'lantern.shade')->get()->keyBy('path');
    expect($policies['decisions/a-product.md']->applies_to)->toBe(['products' => [$this->product->id]])
        ->and($policies['decisions/a-product.md']->trust_level)->toBe(TrustLevelEnum::Authoritative)
        ->and($source->fresh()->trust_level)->toBe(TrustLevelEnum::Authoritative);

    $fleet = $policies['decisions/z-fleet.md'];
    $ranking = new ProductPolicyRankingData($this->product->id, [$fleet->id => $policies['decisions/a-product.md']->id]);
    $hit = app(SearchHitHydratorService::class)->hit($fleet, $fleet->sections()->firstOrFail(),
        TrustLevelEnum::Authoritative->value, 'Lantern shade', 2.0, now(), $ranking);
    expect($hit['score'])->toBe(2.0);

    $credential = app(CreateApiKeyAction::class)->execute(
        principal: $this->key->principal,
        name: 'product session',
        scopeType: ScopeTypeEnum::Product,
        scopeId: $this->product->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
    );
    $headers = ['Authorization' => 'Bearer '.$credential['plain']];
    $query = http_build_query(['q' => 'lantern shade', 'area' => 'lantern-policy', 'scope' => $this->product->id]);
    $live = $this->getJson('/api/v1/context?'.$query, $headers)
        ->assertOk()->assertJsonPath('product_id', $this->product->id)
        ->assertJsonPath('resolved.0.policy_scope', 'product')
        ->assertJsonCount(1, 'resolved')
        ->assertJsonCount(1, 'sections')
        ->assertJsonPath('sections.0.title', 'Product lantern shade');
    expect(array_column($live->json('rules'), 'item'))->toBe($policyType === 'rule' ? [$policies['decisions/a-product.md']->id] : []);

    $this->getJson('/api/v1/search?'.$query.'&session='.$live->json('session'), $headers)
        ->assertOk()->assertJsonCount(2, 'results')
        ->assertJsonPath('results.0.title', 'Product lantern shade')
        ->assertJsonPath('results.0.authority', 'governing')
        ->assertJsonPath('results.1.title', 'Fleet lantern shade')
        ->assertJsonPath('results.1.authority', 'evidence')
        ->assertJsonPath('results.1.status', 'active')
        ->assertJsonPath('results.1.overridden_for_product', true);

    $unscoped = contextPack(['q' => 'lantern shade', 'area' => 'lantern-policy']);
    expect(array_column($unscoped['sections'], 'title'))->toEqualCanonicalizing([
        'Fleet lantern shade', 'Product lantern shade', 'Pinhole lantern shade',
    ])->and(array_unique(array_column($unscoped['sections'], 'overridden_for_product')))->toBe([false]);

    $other = contextPack(['q' => 'lantern shade', 'area' => 'lantern-policy', 'product_id' => $sibling->id]);
    expect(array_column($other['sections'], 'title'))->toBe(['Pinhole lantern shade']);
})->with(['rule', 'decision']);

it('retrieves a policy exception when only the fleet policy matches the task', function (string $policyType): void {
    skipUnlessKeywordSearchSupported();

    $this->product->update(['slug' => 'glowlamp', 'name' => 'Glow Lamp']);
    $source = Source::query()->where('organisation_id', $this->organisation->id)->sole();
    $source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative]);
    $policy = "type: {$policyType}\narea: schema-policy\nresolution_key: schema.freeze\n".($policyType === 'rule' ? "severity: must\n" : '');
    File::put($this->brainPath.'/rules/schema-fleet.md', "---\ntitle: Migration freeze\n{$policy}---\n\n## Migration freeze\n\nStop altering tables after the first stable release.\n");
    File::put($this->brainPath.'/rules/schema-product.md', "---\ntitle: Additive schema\n{$policy}product: glowlamp\n---\n\n## Additive schema\n\nExtend tables with compatible columns.\n");
    app(SourceSyncService::class)->sync($source->fresh());

    foreach ([['q' => 'glowlamp migration freeze candidate'], ['q' => 'migration freeze candidate', 'product_id' => $this->product->id]] as $arguments) {
        $arguments['area'] = 'schema-policy';
        $live = contextPack($arguments);
        foreach ([$live, contextPack([...$arguments, 'session' => $live['session']])] as $pack) {
            expect($pack)->not->toHaveKey('message')
                ->and(array_column(array_column($pack['sections'], 'citation'), 'path'))->toBe(['rules/schema-product.md'])
                ->and($pack['sections'][0]['authority'])->toBe('governing')
                ->and(array_column(array_column($pack['rules'], 'citation'), 'path'))->toBe($policyType === 'rule' ? ['rules/schema-product.md'] : []);
        }
    }
})->with(['rule', 'decision']);

it('keeps eligible fleet and product rules without a resolution key governing', function (): void {
    skipUnlessKeywordSearchSupported();

    $source = Source::query()->where('organisation_id', $this->organisation->id)->sole();
    $source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative]);
    File::put($this->brainPath.'/rules/prism-fleet.md', "---\ntitle: Prism glaze tray\ntype: rule\nseverity: must\narea: prism-policy\n---\n\n## Prism glaze tray\n\nPlace the prism glaze in a covered tray.\n");
    File::put($this->brainPath.'/rules/prism-product.md', "---\ntitle: Prism glaze label\ntype: rule\nseverity: must\narea: prism-policy\nproduct: {$this->product->id}\n---\n\n## Prism glaze label\n\nLabel the prism glaze with the batch number.\n");
    app(SourceSyncService::class)->sync($source->fresh());

    $arguments = ['q' => 'prism glaze', 'product_id' => $this->product->id, 'area' => 'prism-policy'];
    $pack = contextPack($arguments);
    $results = $this->getJson('/api/v1/search?'.http_build_query(['scope' => $this->organisation->id, ...$arguments]), $this->headers)
        ->assertOk()->json('results');

    expect($pack['resolved'])->toBe([])
        ->and(array_column($pack['rules'], 'policy_scope'))->toEqualCanonicalizing(['fleet', 'product']);

    foreach ([$pack['sections'], $results] as $sections) {
        expect(array_column($sections, 'policy_scope'))->toEqualCanonicalizing(['fleet', 'product'])
            ->and(array_column($sections, 'authority'))->toBe(['governing', 'governing'])
            ->and(array_column($sections, 'overridden_for_product'))->toBe([false, false]);
    }
});

it('uses the resolved product rule when equally applicable rules share a key', function (): void {
    skipUnlessKeywordSearchSupported();

    $source = Source::query()->where('organisation_id', $this->organisation->id)->sole();
    $source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative]);
    $policy = "type: rule\nseverity: must\narea: spool-policy\nproduct: {$this->product->id}\nresolution_key: spool.storage\n";
    File::put($this->brainPath.'/rules/z-spool.md', "---\ntitle: Spool storage shelf\n{$policy}---\n\n## Spool storage shelf\n\nPlace the spool on the dry shelf.\n");
    File::put($this->brainPath.'/rules/a-spool.md', "---\ntitle: Spool storage cabinet\n{$policy}---\n\n## Spool storage cabinet\n\nPlace the spool in the narrow cabinet.\n");
    app(SourceSyncService::class)->sync($source->fresh());

    $arguments = ['q' => 'spool storage', 'product_id' => $this->product->id, 'area' => 'spool-policy'];
    $pack = contextPack($arguments);
    foreach ([$pack, contextPack([...$arguments, 'session' => $pack['session']])] as $context) {
        expect(array_column(array_column($context['resolved'], 'citation'), 'path'))->toBe(['rules/z-spool.md'])
            ->and(array_column(array_column($context['rules'], 'citation'), 'path'))->toBe(['rules/z-spool.md']);
    }
});

it('applies the policies of a product the task names without selecting it', function (): void {
    skipUnlessKeywordSearchSupported();

    $this->product->update(['slug' => 'glowlamp', 'name' => 'Glow Lamp']);
    Product::factory()->create(['company_id' => $this->product->company_id, 'slug' => 'pinhole', 'name' => 'Pinhole']);
    $source = Source::query()->where('organisation_id', $this->organisation->id)->sole();
    $source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative]);
    $policy = "type: rule\nseverity: must\narea: shade-policy\nresolution_key: shade.storage\n";
    File::put($this->brainPath.'/rules/shade-fleet.md', "---\ntitle: Shade storage\n{$policy}---\n\n## Shade storage\n\nStore the shade on a padded shelf.\n");
    File::put($this->brainPath.'/rules/shade-glowlamp.md', "---\ntitle: Shade storage drawer\n{$policy}product: glowlamp\n---\n\n## Shade storage\n\nStore the shade in a narrow drawer.\n");
    File::put($this->brainPath.'/rules/shade-pinhole.md', "---\ntitle: Shade storage flat\n{$policy}product: pinhole\n---\n\n## Shade storage\n\nStore the shade folded flat.\n");
    app(SourceSyncService::class)->sync($source->fresh());

    $rulePaths = static fn (array $pack): array => array_column(array_column($pack['rules'], 'citation'), 'path');
    $live = contextPack(['q' => 'Plan the glowlamp-core shade storage']);
    foreach ([$live, contextPack(['q' => 'Plan the Glow Lamp shade storage', 'session' => $live['session']])] as $pack) {
        $sections = array_column($pack['sections'], null, 'title');
        expect($rulePaths($pack))->toBe(['rules/shade-glowlamp.md'])
            ->and($pack['product_id'])->toBeNull()
            ->and($sections['Shade storage drawer']['authority'])->toBe('governing')
            ->and($sections)->not->toHaveKey('Shade storage')
            ->and($sections['Shade storage flat']['authority'])->toBe('evidence');
    }

    // Part of a word is not a name. Between two named products the fleet default stays in force.
    expect($rulePaths(contextPack(['q' => 'Plan the glowlamps shade storage'])))->toBe(['rules/shade-fleet.md'])
        ->and($rulePaths(contextPack(['q' => 'Plan the glowlamp and pinhole shade storage'])))
        ->toEqualCanonicalizing(['rules/shade-fleet.md', 'rules/shade-glowlamp.md', 'rules/shade-pinhole.md']);
});

it('returns a rule that a long document on the same topic outscores, and lists rules past the limit', function (): void {
    skipUnlessKeywordSearchSupported();

    $source = Source::query()->where('organisation_id', $this->organisation->id)->sole();
    $source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative]);
    File::put($this->brainPath.'/rules/kiln-design.md', "---\ntitle: Kiln firing schedule design\narea: kiln\n---\n\n## Kiln firing schedule\n\n".str_repeat('The kiln firing schedule lists glaze cooling, vent timing and shelf loading. ', 6)."\n");
    File::put($this->brainPath.'/rules/kiln-firing.md', "---\ntitle: Approve each firing\ntype: rule\nseverity: must\narea: kiln\n---\n\n## Approve each firing\n\nAsk the studio lead to approve the kiln firing schedule.\n");
    foreach (range(1, 6) as $number) {
        $severity = $number === 6 ? 'should' : 'must';
        File::put($this->brainPath."/rules/kiln-{$number}.md", "---\ntitle: Vent rule {$number}\ntype: rule\nseverity: {$severity}\narea: kiln\n---\n\n## Vent rule {$number}\n\nOpen the kiln vent {$number} times.\n");
        File::put($this->brainPath."/rules/tool-{$number}.md", "---\ntitle: Tool inventory {$number}\ntype: rule\nseverity: must\narea: kiln\n---\n\n## Tool inventory {$number}\n\nCount tool {$number} beside the kiln.\n");
    }
    app(SourceSyncService::class)->sync($source->fresh());

    $rulePaths = static fn (array $pack): array => array_column(array_column($pack['rules'], 'citation'), 'path');
    expect($rulePaths(contextPack(['q' => 'kiln firing schedule with glaze cooling, vent timing and shelf loading'])))
        ->toContain('rules/kiln-firing.md');

    $pack = contextPack(['q' => 'open the kiln vent']);
    $omitted = collect($pack['omitted'])->where('kind', 'rule');
    expect($rulePaths($pack))->toHaveCount(5)
        ->and($omitted->first())->toMatchArray(['path' => 'rules/kiln-6.md', 'reason' => 'rule_limit', 'severity' => 'should'])
        ->and($omitted->where('reason', 'relevance'))->toHaveCount(4);
});

it('returns only new governing guidance for a focused step query in a session', function (): void {
    skipUnlessKeywordSearchSupported();

    $source = Source::query()->where('organisation_id', $this->organisation->id)->sole();
    $source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative]);
    File::put($this->brainPath.'/rules/spindle-guard.md', <<<'MARKDOWN'
        ---
        title: Calibrate the spindle guard
        type: rule
        severity: must
        ---

        # Calibrate the spindle guard

        Calibrate the spindle guard before starting the lathe.
        MARKDOWN);
    $product = $this->product->slug;
    File::put($this->brainPath.'/rules/postgres-lock-deadline.md', <<<MARKDOWN
        ---
        title: PostgreSQL lock deadline
        type: rule
        severity: must
        product: {$product}
        resolution_key: data.postgres-lock-deadline
        ---

        # PostgreSQL lock deadline

        Set a PostgreSQL lock deadline before tightening migration constraints.
        MARKDOWN);
    app(SourceSyncService::class)->sync($source->fresh());

    $opening = mcpContextPack(['q' => 'Calibrate the spindle guard'])->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.rules.0.citation.path', 'rules/spindle-guard.md')
        ->assertJsonCount(1, 'result.structuredContent.rules')
        ->json('result.structuredContent');
    $focus = ['session' => $opening['session'], 'lesson_focus' => 'Prepare the migration constraints'];
    mcpContextPack($focus + ['q' => 'Calibrate the spindle guard'])
        ->assertJsonPath('result.structuredContent.rules', []);

    $step = $focus + ['q' => 'Set a PostgreSQL lock deadline', 'product_id' => $this->product->id];
    mcpContextPack($step)->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.context_delta', 'step')
        ->assertJsonPath('result.structuredContent.session', $opening['session'])
        ->assertJsonPath('result.structuredContent.rules.0.severity', 'must')
        ->assertJsonPath('result.structuredContent.rules.0.citation.path', 'rules/postgres-lock-deadline.md')
        ->assertJsonPath('result.structuredContent.resolved.0.resolution_key', 'data.postgres-lock-deadline')
        ->assertJsonPath('result.structuredContent.sections', []);
    mcpContextPack($step)->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.rules', [])
        ->assertJsonPath('result.structuredContent.resolved', []);
});

it('boosts direct coding topics without losing other governing rules and signals only undelivered decision sections', function (): void {
    skipUnlessKeywordSearchSupported();

    $source = Source::query()->where('organisation_id', $this->organisation->id)->sole();
    $source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative]);
    File::put($this->brainPath.'/rules/mcp-tool-contract.md', <<<'MARKDOWN'
        ---
        title: Keep MCP tool and server contracts consistent
        type: rule
        severity: must
        area: protocol
        ---

        # Keep MCP tool and server contracts consistent

        Use stable names and structured outputs for MCP tools.
        MARKDOWN);
    File::put($this->brainPath.'/rules/no-secrets.md', <<<'MARKDOWN'
        ---
        title: No secrets in Git
        type: rule
        severity: must
        area: protocol
        ---

        # No secrets in Git

        Never commit the real env file with database credentials.
        MARKDOWN);
    File::put($this->brainPath.'/rules/fleet-contracts.md', <<<'MARKDOWN'
        ---
        title: Fleet contracts
        type: decision
        area: fleet-decisions
        ---

        ## MCP tool and server contract

        Keep the MCP tool and server contract consistent across products.
        MARKDOWN);
    app(SourceSyncService::class)->sync($source->fresh());

    $opening = mcpContextPack([
        'q' => 'Update the MCP tool output schema before committing the real env file with database credentials',
        'activity_type' => 'coding',
        'area' => 'protocol',
    ])
        ->json('result.structuredContent');
    expect(array_column(array_column($opening['rules'], 'citation'), 'path'))
        ->toContain('rules/mcp-tool-contract.md', 'rules/no-secrets.md');

    $step = ['session' => $opening['session'], 'q' => 'MCP tool and server contract', 'area' => 'fleet-decisions'];
    $delta = $step + ['lesson_focus' => 'Update the output schema'];
    mcpContextPack($delta)
        ->assertJsonPath('result.structuredContent.context_delta', 'step')
        ->assertJsonPath('result.structuredContent.governing_decisions_omitted', true)
        ->assertJsonPath('result.structuredContent.rules', [])
        ->assertJsonPath('result.structuredContent.sections', []);
    mcpContextPack($step)->assertJsonFragment(['authority' => 'governing', 'type' => 'decision']);
    mcpContextPack($delta)->assertJsonMissingPath('result.structuredContent.governing_decisions_omitted');
});

it('continues past the preview with governing omissions first and checks them against live access', function (): void {
    skipUnlessKeywordSearchSupported();

    $source = Source::query()->where('organisation_id', $this->organisation->id)->sole();
    $source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative]);
    foreach (range(1, 13) as $position) {
        File::put($this->brainPath."/rules/cylinder-{$position}.md",
            "---\ntitle: Cylinder valve {$position}\ntype: rule\nseverity: must\narea: fixtures\n---\n\n# Cylinder valve {$position}\n\nCheck the cylinder valve before use.\n");
    }
    app(SourceSyncService::class)->sync($source->fresh());

    $opening = mcpContextPack(['q' => 'Check the cylinder valve', 'area' => 'fixtures'])->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.omitted.0.kind', 'rule')
        ->assertJsonPath('result.structuredContent.omitted_rule_counts.by_severity.must', 8)
        ->json('result.structuredContent');
    $continuation = ['session' => $opening['session'], 'omitted_cursor' => $opening['omitted_next_cursor']];
    $page = mcpContextPack($continuation)->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.context_delta', 'omissions')
        ->assertJsonPath('result.structuredContent.omitted.0.kind', 'rule')
        ->assertJsonPath('result.structuredContent.rules', [])
        ->assertJsonPath('result.structuredContent.sections', [])
        ->assertJsonPath('result.structuredContent.lessons', [])
        ->json('result.structuredContent');

    $seen = static fn (array $omitted): array => array_map(
        static fn (array $entry): array => [$entry['kind'], $entry['item'], $entry['anchor'] ?? null],
        $omitted,
    );
    $omissions = $opening['omitted'];
    $next = $page;
    do {
        $omissions = [...$omissions, ...$next['omitted']];
        $cursor = $next['omitted_next_cursor'] ?? null;
        if ($cursor !== null) {
            $next = mcpContextPack([...$continuation, 'omitted_cursor' => $cursor])->assertJsonPath('result.isError', false)
                ->json('result.structuredContent');
        }
    } while ($cursor !== null);
    expect($omissions)->toHaveCount($opening['omitted_count'])
        ->and(array_unique($seen($omissions), SORT_REGULAR))->toHaveCount(count($omissions));
    $withdrawn = $page['omitted'][0]['item'];
    Item::query()->findOrFail($withdrawn)->delete();
    mcpContextPack($continuation)->assertJsonPath('result.isError', false)->assertDontSee($withdrawn);

    $other = mcpContextPack(['q' => 'Check the cylinder valve'])->json('result.structuredContent.session');
    mcpContextPack(['session' => $other, 'lesson_focus' => str_repeat('a', 1001)])->assertJsonPath('result.isError', true)
        ->assertJsonPath('result._meta.instituta/error.errors.lesson_focus.0', 'lesson_focus must be non-empty text of at most 1000 characters.')
        ->assertJsonPath('result.content.0.text', '[validation_failed] field lesson_focus: lesson_focus must be non-empty text of at most 1000 characters.');
    $wrongSession = mcpContextPack([...$continuation, 'session' => $other])->assertJsonPath('result.isError', true)
        ->assertJsonPath('result._meta.instituta/error.code', 'session_unavailable');
    expect($wrongSession->json('result.content.0.text'))->toStartWith('[session_unavailable] ');
});

it('gives company and organisation credentials the same named product rules as their sections', function (ScopeTypeEnum $scope): void {
    skipUnlessKeywordSearchSupported();

    $company = $this->product->company;
    $this->product->update(['slug' => 'glowlamp', 'name' => 'Glow Lamp']);
    $sibling = Product::factory()->create(['company_id' => $company->id, 'slug' => 'pinhole', 'name' => 'Pinhole']);
    foreach (['fleet' => null, 'glowlamp' => $this->product, 'pinhole' => $sibling] as $name => $product) {
        $path = $this->brainPath.'/sources/'.$name;
        File::ensureDirectoryExists($path);
        File::put($path."/shade-{$name}.md", "---\ntitle: Shade storage {$name}\ntype: rule\nseverity: must\narea: shade-policy\nresolution_key: shade.storage\n---\n\n## Shade storage\n\nStore the shade the {$name} way.\n");
        $source = app(SourceRegistryService::class)->add($this->organisation, 'Shade '.$name, SourceProviderEnum::Local, localPath: $path, ref: null,
            scopeType: $product === null ? $scope : ScopeTypeEnum::Product,
            companyId: $product === null && $scope === ScopeTypeEnum::Organisation ? null : $company->id, productId: $product?->id);
        $source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative]);
        app(SourceSyncService::class)->sync($source->fresh());
    }

    $scopeId = $scope === ScopeTypeEnum::Company ? $company->id : $this->organisation->id;
    $credential = app(CreateApiKeyAction::class)->execute(principal: $this->key->principal, name: 'scope reader', scopeType: $scope,
        scopeId: $scopeId, role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Restricted);
    $pack = function (string $task) use ($scopeId, $credential): array {
        $pack = $this->getJson('/api/v1/context?'.http_build_query(['scope' => $scopeId, 'q' => $task]), ['Authorization' => 'Bearer '.$credential['plain']])
            ->assertOk()->json();
        $governing = array_filter($pack['sections'], static fn (array $section): bool => $section['authority'] === 'governing');

        return [array_column(array_column($pack['rules'], 'citation'), 'path'), array_values(array_column(array_column($governing, 'citation'), 'path'))];
    };

    expect($pack('Plan the glowlamp shade storage'))->toBe([['shade-glowlamp.md'], ['shade-glowlamp.md']])
        ->and($pack('Plan the shade storage'))->toBe([['shade-fleet.md'], ['shade-fleet.md']]);
})->with([ScopeTypeEnum::Company, ScopeTypeEnum::Organisation]);

it('validates the budget and the scope', function (): void {
    $this->getJson('/api/v1/context?scope='.$this->organisation->id.'&q=teal&budget=100', $this->headers)
        ->assertUnprocessable()
        ->assertJsonPath('error', 'validation_failed');

    $this->getJson('/api/v1/context?scope=someone-else&q=teal', $this->headers)->assertNotFound();
});

it('serves the context pack over MCP and gives it to the assistant first', function (): void {
    skipUnlessKeywordSearchSupported();
    request()->attributes->set('instituta.api_key', $this->key->fresh('principal'));
    request()->attributes->set('instituta.perimeter', app(BrainRequestScopeService::class)->fromApiKey($this->key->fresh('principal')));

    HttpBrainServer::tool(InstitutaContextTool::class, ['q' => 'teal'])
        ->assertOk()
        ->assertSee(['brand/colours', 'Primary: teal, used for actions.']);

    HttpBrainServer::tool(InstitutaContextTool::class, ['q' => ' '])->assertHasErrors(['[validation_failed]']);

    $tools = iterator_to_array((new AppAssistant(app(BrainRequestScopeService::class)->fromApiKey($this->key->fresh('principal'))))->tools());
    expect($tools[0])->toBeInstanceOf(BrainContextTool::class);
});

it('lists a resolved entry that does not fit the budget as omitted', function (): void {
    skipUnlessKeywordSearchSupported();

    $pack = contextPack(['q' => 'teal', 'product_id' => $this->product->id, 'budget' => 500]);

    expect(array_column($pack['resolved'], 'resolution_key'))->not->toContain('rules.handbook')
        ->and(array_column($pack['omitted'], 'resolution_key'))->toContain('rules.handbook');
});

it('counts citations and omissions against the budget', function (int $budget): void {
    skipUnlessKeywordSearchSupported();

    $pack = contextPack(['q' => 'teal', 'product_id' => $this->product->id, 'budget' => $budget]);

    expect($pack['response_token_estimate'])->toBeLessThanOrEqual($budget)
        ->and($pack['sections'])->not->toBeEmpty()
        ->and($pack['omitted'])->not->toBeEmpty();
})->with([500, 1500, 2000]);

it('keeps relevant must rules even when their statements exceed the full budget', function (): void {
    skipUnlessKeywordSearchSupported();

    $source = Source::query()->where('organisation_id', $this->organisation->id)->sole();
    $source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative]);
    $summary = str_repeat('Inspect the lathe guard before every run. ', 55);
    File::put($this->brainPath.'/rules/lathe-must.md', "---\ntype: rule\nseverity: must\narea: lathe\nsummary: {$summary}\n---\n\n## Lathe guard\n\nInspect the lathe guard.\n");
    File::put($this->brainPath.'/rules/lathe-should.md', "---\ntype: rule\nseverity: should\narea: lathe\n---\n\n## Lathe guard\n\nLabel the lathe guard.\n");
    app(SourceSyncService::class)->sync($source->fresh());

    $pack = contextPack(['q' => 'lathe guard', 'area' => 'lathe', 'budget' => 500]);
    $optionalItem = Item::query()->where('source_id', $source->id)->where('path', 'rules/lathe-should.md')->sole();
    $omittedRules = array_values(array_filter($pack['omitted'], static fn (array $row): bool => $row['kind'] === 'rule'));

    expect(array_column($pack['rules'], 'severity'))->toBe(['must'])
        ->and($pack['rules'][0]['is_truncated'])->toBeFalse()
        ->and($pack['token_estimate'])->toBeGreaterThan($pack['budget'])
        ->and($pack['sections'])->toBeEmpty()
        ->and($omittedRules)->toHaveCount(1)
        ->and($omittedRules[0])->toMatchArray(['item' => $optionalItem->id, 'reason' => 'budget']);
});

it('marks a clipped generated rule statement and cites the complete section', function (): void {
    skipUnlessKeywordSearchSupported();

    $source = Source::query()->where('organisation_id', $this->organisation->id)->sole();
    $source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative]);
    $rule = str_repeat('Inspect the lathe guard before every run. ', 8).'Stop if the guard is loose.';
    File::put($this->brainPath.'/rules/lathe-must.md', "---\ntype: rule\nseverity: must\narea: lathe\n---\n\n## Lathe guard\n\n{$rule}\n");
    app(SourceSyncService::class)->sync($source->fresh());

    $pack = contextPack(['q' => 'lathe guard', 'area' => 'lathe', 'budget' => 4000]);

    expect($pack['rules'][0]['is_truncated'])->toBeTrue()
        ->and($pack['rules'][0]['statement'])->toEndWith('…')
        ->and($pack['sections'][0]['citation']['path'])->toBe($pack['rules'][0]['citation']['path'])
        ->and($pack['sections'][0]['markdown'])->toContain($rule);
});

it('filters incidental rule hits in hybrid context even when only keyword search finds results', function (): void {
    skipUnlessKeywordSearchSupported();

    $source = Source::query()->where('organisation_id', $this->organisation->id)->sole();
    $source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative]);
    $fixture = base_path('evals/fixtures/v4/asterglen-fleet');
    File::copy($fixture.'/frost-tension.md', $this->brainPath.'/rules/frost-tension.md');
    File::copy($fixture.'/loom-cabinet.md', $this->brainPath.'/rules/loom-cabinet.md');
    app(SourceSyncService::class)->sync($source->fresh());

    config(['ai.embeddings.enabled' => true, 'ai.embeddings.dimensions' => 2]);
    Embeddings::fake([[[1.0, 0.0]]]);

    $pack = contextPack(['q' => 'frost tension inspection', 'area' => 'loom-service']);

    expect($pack['mode'])->toBe('hybrid')
        ->and(array_column($pack['rules'], 'severity'))->toBe(['should'])
        ->and($pack['rules'][0]['citation']['path'])->toBe('rules/frost-tension.md');
});

it('admits a governing rule supported by both semantic and sparse keyword matches', function (): void {
    skipUnlessKeywordSearchSupported();

    $source = Source::query()->where('organisation_id', $this->organisation->id)->sole();
    $source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative]);
    File::copy(base_path('evals/fixtures/v4/asterglen-fleet/loom-cabinet.md'), $this->brainPath.'/rules/loom-cabinet.md');
    app(SourceSyncService::class)->sync($source->fresh());

    config(['ai.embeddings.enabled' => true, 'ai.embeddings.dimensions' => 2]);
    Embeddings::fake(fn () => [[1.0, 0.0]]);
    $rule = Item::query()->where('source_id', $source->id)->where('path', 'rules/loom-cabinet.md')->sole();
    app(BrainEmbeddingService::class)->embedSection($rule->sections()->sole());

    $query = 'inspection safeguard';
    $this->getJson('/api/v1/search?'.http_build_query(['scope' => $this->organisation->id, 'q' => $query, 'mode' => 'hybrid']), $this->headers)
        ->assertOk()->assertJsonPath('results.0.match', 'both');
    $pack = contextPack(['q' => $query, 'area' => 'loom-service']);
    expect($pack['mode'])->toBe('hybrid')
        ->and(array_column($pack['rules'], 'item'))->toBe([$rule->id]);
});

it('keeps incidental keyword matches out of governing rule statements', function (): void {
    skipUnlessKeywordSearchSupported();

    $source = Source::query()->where('organisation_id', $this->organisation->id)->sole();
    $source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative]);
    $rule = "type: rule\nseverity: must\narea: gauges\n";
    File::put($this->brainPath.'/rules/gauge-setting.md', "---\ntitle: Sensor calibration\n{$rule}---\n\n## Sensor calibration\n\nCalibrate the sensor against the reference gauge.");
    File::put($this->brainPath.'/rules/label-storage.md', "---\ntitle: Label storage\n{$rule}---\n\n## Label storage\n\nPut spare sensor labels in a dry cabinet.");
    File::put($this->brainPath.'/rules/bin-storage.md', "---\ntitle: Bin storage\n{$rule}---\n\n## Bin storage\n\nStore the empty bin next to the other bins.");
    app(SourceSyncService::class)->sync($source->fresh());

    foreach (['sensor', 'sensor calibration bin'] as $query) {
        $arguments = ['q' => $query, 'area' => 'gauges'];
        $pack = contextPack($arguments);
        foreach ([$pack, contextPack([...$arguments, 'session' => $pack['session']])] as $answer) {
            expect(array_column(array_column($answer['rules'], 'citation'), 'path'))->toBe(['rules/gauge-setting.md'])
                ->and(collect($answer['omitted'])->where('kind', 'rule')->where('reason', 'relevance')->pluck('path')->all())
                ->toContain('rules/label-storage.md');
        }
    }

    $pack = contextPack(['q' => 'cabinet', 'area' => 'gauges']);
    expect(array_column(array_column($pack['rules'], 'citation'), 'path'))->toBe(['rules/label-storage.md']);
});

it('keeps governing rule order when a coding activity hint is added', function (): void {
    skipUnlessKeywordSearchSupported();
    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false]);

    $source = Source::query()->where('organisation_id', $this->organisation->id)->sole();
    $source->update(['trust_level' => TrustLevelEnum::Authoritative, 'maximum_trust_level' => TrustLevelEnum::Authoritative]);
    $rule = "---\ntitle: Tool descriptions\ntype: rule\nseverity: must\narea: %s\n---\n\n# Tool descriptions\n\nKeep MCP tool names and descriptions stable when updating tools.\n";
    File::put($this->brainPath.'/rules/freeze-cut.md', sprintf($rule, 'product-operations'));
    File::put($this->brainPath.'/rules/mcp-contract.md', sprintf($rule, 'api-contracts'));
    app(SourceSyncService::class)->sync($source->fresh());

    $rules = fn (array $hints): array => test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
        'name' => 'instituta_context',
        'arguments' => ['q' => 'MCP tool descriptions', 'budget' => 4000, ...$hints],
    ]], [
        ...$this->headers,
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0],
    ])->assertOk()->json('result.structuredContent.rules');

    $unhinted = $rules([]);
    expect(array_column(array_column($unhinted, 'citation'), 'path'))->toBe(['rules/freeze-cut.md', 'rules/mcp-contract.md'])
        ->and($rules(['activity_type' => 'coding']))->toBe($unhinted);
});

it('answers the assistant tool with the pack as JSON', function (): void {
    skipUnlessKeywordSearchSupported();

    request()->attributes->set('instituta.api_key', $this->key);
    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($this->key->fresh('principal'));

    $answer = json_decode((new BrainContextTool($perimeter))->handle(new Request(['q' => 'teal', 'product_id' => $this->product->id, 'area' => 'rules'])), true);

    expect(array_column($answer['sections'], 'anchor'))->toContain('brand/colours')
        ->and($answer['budget'])->toBe(3000);
});
