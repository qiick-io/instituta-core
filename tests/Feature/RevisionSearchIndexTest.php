<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\RemoveSourceAction;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\Organisation;
use App\Models\Principal;
use App\Services\RevisionSearchIndexService;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use App\Services\SourceWritePressureService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;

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

function pinnedAnswers(string $session, string $q): array
{
    return [
        test()->getJson('/api/v1/search?'.http_build_query(['scope' => test()->organisation->id, 'q' => $q, 'session' => $session]), test()->headers)->assertOk()->json('results'),
        test()->getJson('/api/v1/context?'.http_build_query(['scope' => test()->organisation->id, 'q' => $q, 'session' => $session]), test()->headers)->assertOk()->json('sections'),
    ];
}

it('returns the same pinned search and context answers as the full revision scan', function (): void {
    config(['api.default_rate_limit_per_minute' => 1000, 'instituta.mcp.rate_limit_per_minute' => 1000]);
    $session = $this->getJson('/api/v1/context?scope='.$this->organisation->id.'&q=teal', $this->headers)->assertOk()->json('session');
    expect(DB::table('revision_search_marks')->count())->toBe(ItemRevision::query()->count())
        ->and(DB::table('revision_search_terms')->where('term', 'teal')->count())->toBeGreaterThan(0);

    $queries = ['teal', 'pipe', 'deploy', 'supercal', 'engin', 'policies', 'company policy', 'on-call rotation', 'retry', 'strasse', 'Ŝtraße', 'deployed rollback',
        'supercalifragilistic', str_repeat('x', 70), 'how to', 'the', 'nothing-matches-zzz', 'EU hosting retention'];

    $matched = 0;
    foreach ($queries as $q) {
        // Without marks every revision is scanned, exactly as before the index.
        DB::table('revision_search_marks')->delete();
        $scanned = pinnedAnswers($session, $q);
        $this->artisan('instituta:index-revision-search')->assertSuccessful();
        $indexed = pinnedAnswers($session, $q);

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

it('scans revisions written without complete words, as after a rollback, until the backfill completes them', function (): void {
    $session = $this->getJson('/api/v1/context?scope='.$this->organisation->id.'&q=teal', $this->headers)->assertOk()->json('session');
    $hosting = ItemRevision::query()->where('stable_key', 'decisions/hosting')->sole();
    // An older release or a failed write leaves no words, or only some, and no mark.
    DB::table('revision_search_terms')->where('item_revision_id', $hosting->id)->where('term', '!=', 'we')->delete();
    DB::table('revision_search_marks')->where('item_revision_id', $hosting->id)->delete();

    $this->getJson('/api/v1/search?'.http_build_query(['scope' => $this->organisation->id, 'q' => 'hosting', 'session' => $session]), $this->headers)
        ->assertOk()->assertJsonPath('results.0.title', 'Hosting decision');

    $this->artisan('instituta:index-revision-search')->expectsOutputToContain('1 revisions indexed')->assertSuccessful();
    expect(DB::table('revision_search_marks')->where('item_revision_id', $hosting->id)->exists())->toBeTrue()
        ->and(DB::table('revision_search_terms')->where('item_revision_id', $hosting->id)->where('term', 'hosting')->exists())->toBeTrue();
    $this->artisan('instituta:index-revision-search')->expectsOutputToContain('0 revisions indexed')->assertSuccessful();
});

it('keeps a publication when its words cannot be written', function (): void {
    if (DB::getDriverName() === 'mysql') {
        $this->markTestSkipped('MySQL commits DDL, which would end the test transaction.');
    }

    Schema::rename('revision_search_terms', 'revision_search_terms_away');
    File::put($this->brainPath.'/decisions/hosting.md', "---\ntitle: Hosting decision\narea: decisions\n---\n\n# Hosting decision\n\n## Why\n\nWe host the brain on quokka servers.\n");
    app(SourceSyncService::class)->sync($this->source->fresh());
    Schema::rename('revision_search_terms_away', 'revision_search_terms');

    $revision = ItemRevision::query()->where('stable_key', 'decisions/hosting')->latest('id')->first();
    expect($this->source->fresh()->sync_status->value ?? $this->source->fresh()->sync_status)->not->toBe('failed')
        ->and($revision?->getRawOriginal('metadata'))->toContain('quokka')
        ->and(DB::table('revision_search_marks')->where('item_revision_id', $revision?->id)->exists())->toBeFalse();

    $session = $this->getJson('/api/v1/context?scope='.$this->organisation->id.'&q=teal', $this->headers)->assertOk()->json('session');
    $this->getJson('/api/v1/search?'.http_build_query(['scope' => $this->organisation->id, 'q' => 'quokka', 'session' => $session]), $this->headers)
        ->assertOk()->assertJsonPath('results.0.title', 'Hosting decision');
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
        ->toContain('native', 'zebra', 'crossing', 'quokkas', 'wander')
        ->and(DB::table('revision_search_marks')->where('item_revision_id', $revision->id)->exists())->toBeTrue();
});

it('erases the words of revisions with their source', function (): void {
    $revisionIds = ItemRevision::query()->where('source_id', $this->source->id)->pluck('id')->all();
    expect(DB::table('revision_search_terms')->whereIn('item_revision_id', $revisionIds)->exists())->toBeTrue();

    app(RemoveSourceAction::class)->execute($this->source);

    expect(DB::table('revision_search_terms')->whereIn('item_revision_id', $revisionIds)->exists())->toBeFalse()
        ->and(DB::table('revision_search_marks')->whereIn('item_revision_id', $revisionIds)->exists())->toBeFalse();
});

it('pauses the backfill while the database is under write pressure', function (): void {
    DB::table('revision_search_marks')->delete();
    Sleep::fake();
    $pressure = Mockery::mock(SourceWritePressureService::class);
    $pressure->shouldReceive('isUnderPressure')->andReturn(true, false);
    app()->instance(SourceWritePressureService::class, $pressure);

    $this->artisan('instituta:index-revision-search')->assertSuccessful();

    Sleep::assertSleptTimes(1);
    expect(DB::table('revision_search_marks')->count())->toBe(ItemRevision::query()->count());
});

/** Fail the next word insert like MySQL does, with the content words in the formatted SQL. */
function failNextWordInsert(int $mysqlError, string $message, string $sqlState = 'HY000'): void
{
    $hasFailed = false;
    DB::listen(static function (QueryExecuted $query) use (&$hasFailed, $mysqlError, $message, $sqlState): void {
        if ($hasFailed || ! str_contains($query->sql, 'revision_search_terms') || ! str_starts_with(strtolower($query->sql), 'insert')) {
            return;
        }

        $hasFailed = true;
        $pdo = new PDOException("SQLSTATE[$sqlState]: General error: $mysqlError $message");
        $pdo->errorInfo = [$sqlState, $mysqlError, $message];

        throw new QueryException($query->connectionName, $query->sql, $query->bindings, $pdo);
    });
}

function rollsBackOnTimeout(): bool
{
    return DB::getDriverName() === 'mysql' && (int) DB::selectOne('SELECT @@GLOBAL.innodb_rollback_on_timeout AS enabled')->enabled === 1;
}

it('keeps a publication through a lock wait timeout on its words', function (): void {
    if (rollsBackOnTimeout()) {
        $this->markTestSkipped('This server rolls back the whole transaction on a lock wait timeout.');
    }

    File::put($this->brainPath.'/decisions/hosting.md', "---\ntitle: Hosting decision\narea: decisions\n---\n\n# Hosting decision\n\n## Why\n\nWe host the brain on wombat servers.\n");
    failNextWordInsert(1205, 'Lock wait timeout exceeded; try restarting transaction');

    app(SourceSyncService::class)->sync($this->source->fresh());

    $revision = ItemRevision::query()->where('stable_key', 'decisions/hosting')->latest('id')->firstOrFail();
    expect($this->source->fresh()->last_sync_report['reason'] ?? null)->toBeNull()
        ->and($revision->getRawOriginal('metadata'))->toContain('wombat')
        ->and(DB::table('revision_search_marks')->where('item_revision_id', $revision->id)->exists())->toBeFalse();
});

it('stores no SQL or content words when a deadlock fails the publication', function (): void {
    File::put($this->brainPath.'/decisions/hosting.md', "---\ntitle: Hosting decision\narea: decisions\n---\n\n# Hosting decision\n\n## Why\n\nWe host the brain on wombat servers.\n");
    failNextWordInsert(1213, 'Deadlock found when trying to get lock; try restarting transaction', '40001');

    app(SourceSyncService::class)->sync($this->source->fresh());

    $report = $this->source->fresh()->last_sync_report;
    expect($report['reason'])->toBe('sync_failed')
        ->and($report['message'])->toBe('The database could not publish this source.')
        ->and(json_encode($report))->not->toContain('wombat')->not->toContain('revision_search_terms');
});

it('fails the backfill with the number of revisions it could not index', function (): void {
    DB::table('revision_search_marks')->delete();
    failNextWordInsert(1366, 'Incorrect string value');

    $this->artisan('instituta:index-revision-search')
        ->expectsOutputToContain('1 revisions are still not indexed')
        ->assertFailed();

    expect(DB::table('revision_search_marks')->count())->toBe(ItemRevision::query()->count() - 1);
    $this->artisan('instituta:index-revision-search')->expectsOutputToContain('1 revisions indexed')->assertSuccessful();
});

it('fails the publication when a lock wait timeout rolled back its transaction', function (): void {
    if (! rollsBackOnTimeout()) {
        $this->markTestSkipped('Needs MySQL started with innodb_rollback_on_timeout=ON.');
    }

    File::put($this->brainPath.'/decisions/hosting.md', "---\ntitle: Hosting decision\narea: decisions\n---\n\n# Hosting decision\n\n## Why\n\nWe host the brain on wombat servers.\n");
    failNextWordInsert(1205, 'Lock wait timeout exceeded; try restarting transaction');

    app(SourceSyncService::class)->sync($this->source->fresh());

    $report = $this->source->fresh()->last_sync_report;
    expect($report['message'])->toBe('The database could not publish this source.')
        ->and(json_encode($report))->not->toContain('wombat');
});

it('does not count a revision deleted before its mark was written', function (): void {
    $revision = ItemRevision::query()->where('stable_key', 'decisions/hosting')->sole();
    $stale = $revision->replicate()->forceFill(['id' => $revision->id]);
    DB::table('revision_search_marks')->where('item_revision_id', $revision->id)->delete();
    DB::table('vault_version_items')->where('item_revision_id', $revision->id)->delete();
    $revision->delete();

    expect(app(RevisionSearchIndexService::class)->index($stale))->toBeFalse()
        ->and(DB::table('revision_search_marks')->where('item_revision_id', $revision->id)->exists())->toBeFalse();
});
