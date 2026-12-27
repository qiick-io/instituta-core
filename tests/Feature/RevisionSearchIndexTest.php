<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\Organisation;
use App\Models\Principal;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/** Pinned search narrows revisions with the word index and must rank exactly like the full scan. */
beforeEach(function (): void {
    config(['instituta.mcp.enabled' => true]);

    $this->brainPath = storage_path('framework/testing/revision-search-'.uniqid());
    File::copyDirectory(base_path('tests/Unit/Brain/Fixtures/native'), $this->brainPath);
    File::put($this->brainPath.'/rules/brand.md', "---\ntitle: Brand policies\narea: rules\n---\n\n# Brand policies\n\nThe brand.\n\n## Colours\n\nPrimary: teal. Secondary companies use Ŝtraße blue.\n\n## On-call rotation\n\nThe on call engineer replies within retries.\n");
    File::put($this->brainPath.'/rules/release.md', "---\ntitle: Release policy\narea: rules\n---\n\n# Release policy\n\n## Deploys\n\nDeploying needs a green pipeline and a rollback plan for the Teal service.\n\n## Words\n\n".str_repeat('x', 80)." supercalifragilistic retrieve.\n");
    File::put($this->brainPath.'/decisions/hosting.md', "---\ntitle: Hosting decision\narea: decisions\n---\n\n# Hosting decision\n\n## Why\n\nWe host the company brain in the EU. Policy on retention stays.\n");

    $this->organisation = Organisation::factory()->create();
    $this->source = app(SourceRegistryService::class)->add($this->organisation, 'Brand fixture', SourceProviderEnum::Local, localPath: $this->brainPath, ref: null, isShared: true);
    app(SourceSyncService::class)->sync($this->source->fresh());

    $principal = Principal::factory()->create(['organisation_id' => $this->organisation->id]);
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $this->organisation->id, 'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Restricted]);
    $created = app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'reader',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $this->organisation->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Internal,
    );
    $this->headers = ['Authorization' => 'Bearer '.$created['plain']];
});

afterEach(function (): void {
    File::deleteDirectory($this->brainPath);
});

it('returns the same pinned search and context answers as the full revision scan', function (): void {
    config(['api.default_rate_limit_per_minute' => 1000, 'instituta.mcp.rate_limit_per_minute' => 1000]);
    $session = $this->getJson('/api/v1/context?scope='.$this->organisation->id.'&q=teal', $this->headers)->assertOk()->json('session');
    expect(DB::table('revision_search_index_status')->value('ready'))->toBeTruthy()
        ->and(DB::table('revision_search_terms')->where('term', 'teal')->count())->toBeGreaterThan(0);

    $queries = ['teal', 'pipe', 'deploy', 'supercal', 'engin', 'policies', 'company policy', 'on-call rotation', 'retry', 'strasse', 'Ŝtraße', 'deployed rollback',
        'supercalifragilistic', str_repeat('x', 70), 'how to', 'the', 'nothing-matches-zzz', 'EU hosting retention'];
    $answers = static fn (bool $isReady, string $q): array => [
        test()->getJson('/api/v1/search?'.http_build_query(['scope' => test()->organisation->id, 'q' => $q, 'session' => $session]), test()->headers)->assertOk()->json('results'),
        test()->getJson('/api/v1/context?'.http_build_query(['scope' => test()->organisation->id, 'q' => $q, 'session' => $session]), test()->headers)->assertOk()->json('sections'),
    ];

    $matched = 0;
    foreach ($queries as $q) {
        DB::table('revision_search_index_status')->update(['ready' => false]);
        $scanned = $answers(false, $q);
        DB::table('revision_search_index_status')->update(['ready' => true]);
        $indexed = $answers(true, $q);

        expect($indexed)->toBe($scanned, $q);
        $matched += (int) ($scanned[0] !== []);
    }

    expect($matched)->toBeGreaterThan(8);
});

it('narrows pinned search to revisions with a matching word', function (): void {
    $session = $this->getJson('/api/v1/context?scope='.$this->organisation->id.'&q=teal', $this->headers)->assertOk()->json('session');
    $connection = DB::connection();
    $connection->enableQueryLog();

    try {
        $this->getJson('/api/v1/search?'.http_build_query(['scope' => $this->organisation->id, 'q' => 'hosting', 'session' => $session]), $this->headers)
            ->assertOk()->assertJsonPath('results.0.title', 'Hosting decision');
        $queries = array_column($connection->getQueryLog(), 'query');
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    expect(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'revision_search_terms')))->not->toBeEmpty();
});

it('indexes native revisions from their markdown', function (): void {
    $item = Item::factory()->create([
        'source_id' => $this->source->id,
        'organisation_id' => $this->organisation->id,
        'status' => ItemStatusEnum::Active,
        'title' => 'Native note',
        'path' => 'notes/native.md',
        'stable_key' => 'notes/native.md',
    ]);
    $revision = ItemRevision::query()->forceCreate([
        ...$item->only(['source_id', 'organisation_id', 'company_id', 'product_id', 'stable_key', 'path', 'visibility', 'type', 'area', 'status', 'trust_level']),
        'item_id' => $item->id,
        'revision_hash' => hash('sha256', 'native'),
        'native_markdown' => "# Native note\n\n## Zebra crossing\n\nQuokkas wander.\n",
        'metadata' => ['item' => [...$item->only(['id', 'title', 'path']), 'organisation_id' => $item->organisation_id], 'sections' => [], 'tables' => [], 'links' => []],
        'created_at' => now(),
    ]);

    expect(DB::table('revision_search_terms')->where('item_revision_id', $revision->id)->pluck('term')->all())
        ->toContain('native', 'zebra', 'crossing', 'quokkas', 'wander');

    $revision->delete();
    expect(DB::table('revision_search_terms')->where('item_revision_id', $revision->id)->exists())->toBeFalse();
});

it('backfills existing revisions from the last checkpoint', function (): void {
    $revisionIds = ItemRevision::query()->orderBy('id')->pluck('id')->all();
    $expected = DB::table('revision_search_terms')->count();
    expect(count($revisionIds))->toBeGreaterThan(2)->and($expected)->toBeGreaterThan(0);

    DB::table('revision_search_terms')->delete();
    DB::table('revision_search_index_status')->update(['ready' => false, 'last_revision_id' => $revisionIds[0]]);
    $this->artisan('instituta:index-revision-search')->assertSuccessful();

    expect(DB::table('revision_search_terms')->where('item_revision_id', $revisionIds[0])->exists())->toBeFalse()
        ->and(DB::table('revision_search_terms')->where('item_revision_id', $revisionIds[1])->exists())->toBeTrue()
        ->and(DB::table('revision_search_index_status')->first(['ready', 'last_revision_id']))
        ->toEqual((object) ['ready' => 1, 'last_revision_id' => null]);

    DB::table('revision_search_index_status')->update(['ready' => false]);
    $this->artisan('instituta:index-revision-search')->assertSuccessful();
    expect(DB::table('revision_search_terms')->count())->toBe($expected);

    $this->artisan('instituta:index-revision-search')->expectsOutputToContain('already ready')->assertSuccessful();
});
