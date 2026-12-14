<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Principal;
use App\Services\BrainEmbeddingService;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use Illuminate\Support\Facades\File;
use Laravel\Ai\Embeddings;

/**
 * Search hits point at the matching section (#216), so an agent opens it directly.
 */
beforeEach(function (): void {
    $this->brainPath = storage_path('framework/testing/section-search-'.uniqid());
    File::copyDirectory(base_path('tests/Unit/Brain/Fixtures/native'), $this->brainPath);
    File::put($this->brainPath.'/rules/brand.md', <<<'MARKDOWN'
        ---
        title: Brand
        area: rules
        ---

        # Brand

        The brand of the fixture company.

        ## Colours

        Primary: teal, used for actions.

        ## Typography

        Inter for the interface.

        ## Voice

        Calm and precise, never teal-coloured prose.
        MARKDOWN);

    $organisation = Organisation::factory()->create();
    $this->scope = $organisation->id;
    $this->source = app(SourceRegistryService::class)->add($organisation, 'Brand fixture', SourceProviderEnum::Local, localPath: $this->brainPath, ref: null, isShared: true);
    app(SourceSyncService::class)->sync($this->source->fresh());

    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $organisation->id, 'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Restricted]);
    $this->plain = app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'search',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $organisation->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
    )['plain'];
});

afterEach(function (): void {
    File::deleteDirectory($this->brainPath);
});

it('returns the matching section with its anchor, heading and cited section', function (): void {
    skipUnlessKeywordSearchSupported();
    $this->getJson('/api/v1/search?scope='.$this->scope.'&q=Inter', ['Authorization' => 'Bearer '.$this->plain])
        ->assertOk()
        ->assertJsonPath('results.0.anchor', 'brand/typography')
        ->assertJsonPath('results.0.heading', 'Typography')
        ->assertJsonPath('results.0.citation.section', 'brand/typography')
        ->assertJsonPath('results.0.citation.path', 'rules/brand.md');
});

it('lists at most two sections of the same item', function (): void {
    skipUnlessKeywordSearchSupported();

    $response = $this->getJson('/api/v1/search?scope='.$this->scope.'&q=teal', ['Authorization' => 'Bearer '.$this->plain])->assertOk();

    $brandHits = collect($response->json('results'))->where('citation.path', 'rules/brand.md');

    expect($brandHits)->toHaveCount(2)
        ->and($brandHits->pluck('anchor')->all())->each->toBeString();
});

it('finds a section that contains only some of the words (#217)', function (): void {
    skipUnlessKeywordSearchSupported();
    $this->getJson('/api/v1/search?scope='.$this->scope.'&q=Inter%20nonexistentword', ['Authorization' => 'Bearer '.$this->plain])
        ->assertOk()
        ->assertJsonPath('mode', 'keyword')
        ->assertJsonPath('results.0.anchor', 'brand/typography');
});

it('merges keyword and semantic hits when embeddings are on, and searches by meaning alone on request (#217)', function (): void {
    skipUnlessKeywordSearchSupported();
    config(['ai.embeddings.enabled' => true, 'ai.embeddings.dimensions' => 2]);
    // Every section and the query embed to the same vector: semantic search ranks all sections.
    Embeddings::fake(fn () => [[1.0, 0.0]]);

    foreach (ItemSection::query()->get() as $section) {
        app(BrainEmbeddingService::class)->embedSection($section);
    }

    $hybrid = $this->getJson('/api/v1/search?scope='.$this->scope.'&q=Inter', ['Authorization' => 'Bearer '.$this->plain])
        ->assertOk()
        ->assertJsonPath('mode', 'hybrid');

    $matches = collect($hybrid->json('results'))->pluck('match');
    expect($hybrid->json('results.0.anchor'))->toBe('brand/typography')
        ->and($matches->contains(fn (string $match): bool => $match !== 'keyword'))->toBeTrue();

    $this->getJson('/api/v1/search?scope='.$this->scope.'&q=colore%20principale&mode=semantic', ['Authorization' => 'Bearer '.$this->plain])
        ->assertOk()
        ->assertJsonPath('mode', 'semantic')
        ->assertJsonPath('results.0.match', 'semantic');
});

it('falls back to keyword search when semantic search is asked for but embeddings are off (#217)', function (): void {
    skipUnlessKeywordSearchSupported();
    $this->getJson('/api/v1/search?scope='.$this->scope.'&q=Inter&mode=semantic', ['Authorization' => 'Bearer '.$this->plain])
        ->assertOk()
        ->assertJsonPath('mode', 'keyword');
});

it('treats punctuation in keyword queries as literal word boundaries', function (): void {
    skipUnlessKeywordSearchSupported();

    $this->getJson('/api/v1/search?'.http_build_query(['scope' => $this->scope, 'q' => '"teal-coloured"']),
        ['Authorization' => 'Bearer '.$this->plain])
        ->assertOk()
        ->assertJsonPath('results.0.anchor', 'brand/voice');
});

it('returns canonical sections and keeps supersession and instruction authority separate from source trust', function (): void {
    skipUnlessKeywordSearchSupported();

    $rule = <<<'MARKDOWN'
        ---
        title: Lumen transfer
        type: rule
        area: rules
        severity: must
        stable_key: rule.lumen-transfer
        sections:
          obsolete-transfer:
            superseded_by: rule.lumen-transfer#current-transfer
        ---

        # Current transfer

        Record the lumen transfer in the copper ledger.

        # Obsolete transfer

        Record the lumen transfer in the paper register.
        MARKDOWN;
    File::put($this->brainPath.'/rules/lumen-transfer.md', $rule);
    File::put($this->brainPath.'/rules/lumen-copy.md', str_replace(
        ['stable_key: rule.lumen-transfer', '# Current transfer'],
        ['canonical_key: rule.lumen-transfer', "# Current transfer\n<!-- Generated from the canonical rule. -->"],
        $rule,
    ));
    File::put($this->brainPath.'/rules/field-audit.md', "---\ntitle: Lumen transfer audit\narea: rules\ntype: reference\nseverity: must\n---\n\n## Audit notes\n\nReview the lumen transfer.");
    File::put($this->brainPath.'/rules/field-archive.md', "---\ntitle: Lumen transfer archive\narea: rules\ntype: archive\n---\n\n## Archive\n\nLumen transfer history.");
    $this->source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative]);
    app(SourceSyncService::class)->sync($this->source->fresh());

    $headers = ['Authorization' => 'Bearer '.$this->plain];
    $arguments = http_build_query(['scope' => $this->scope, 'q' => 'lumen transfer', 'area' => 'rules']);
    $response = $this->getJson('/api/v1/search?'.$arguments, $headers)->assertOk()->assertJsonPath('area', 'rules');
    $hits = collect($response->json('results'));
    expect($hits->pluck('citation.path')->all())->toBe([
        'rules/lumen-transfer.md', 'rules/field-audit.md', 'rules/lumen-transfer.md',
    ])->and($hits->pluck('authority')->all())->toBe(['governing', 'evidence', 'evidence'])
        ->and($hits->pluck('trust')->unique()->values()->all())->toBe(['authoritative']);

    $this->getJson('/api/v1/context?'.$arguments, $headers)->assertOk()
        ->assertJsonPath('sections.0.authority', 'governing')
        ->assertJsonPath('sections.2.superseded_by', 'rule.lumen-transfer#current-transfer')
        ->assertJsonPath('sections.2.status', 'superseded')
        ->assertJsonMissing(['statement' => 'Record the lumen transfer in the copper ledger.']);

    $item = Item::query()->where('stable_key', 'rule.lumen-transfer')->sole();
    $this->getJson('/api/v1/items/'.$item->id.'/sections/obsolete-transfer?scope='.$this->scope, $headers)
        ->assertOk()
        ->assertJsonPath('status', 'superseded')
        ->assertJsonPath('authority', 'evidence')
        ->assertJsonPath('superseded_by', 'rule.lumen-transfer#current-transfer');

    foreach (['lumen-transfer', 'lumen-copy'] as $name) {
        $path = $this->brainPath.'/rules/'.$name.'.md';
        File::put($path, preg_replace('/^sections:\n(?: +.*\n)+/m', '', File::get($path)));
    }
    app(SourceSyncService::class)->sync($this->source->fresh());

    $this->getJson('/api/v1/context?'.$arguments, $headers)->assertOk()
        ->assertJsonCount(1, 'rules')
        ->assertJsonPath('rules.0.citation.path', 'rules/lumen-transfer.md');
});
