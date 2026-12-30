<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Actions\ResetLegacySourceSharingAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ItemChangeKindEnum;
use App\Enums\SourceProviderEnum;
use App\Jobs\SyncSourceJob;
use App\Mcp\Servers\HttpBrainServer;
use App\Mcp\Tools\Http\InstitutaChangesTool;
use App\Mcp\Tools\Http\InstitutaReadTool;
use App\Models\AgentSession;
use App\Models\Company;
use App\Models\ContextFreeze;
use App\Models\Item;
use App\Models\ItemAlias;
use App\Models\ItemChange;
use App\Models\ItemRevision;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Source;
use App\Models\VaultVersion;
use App\Services\BrainRequestScopeService;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Laravel\Mcp\Enums\ProtocolVersion;

/**
 * What changed in the brain since a date or version (#228).
 */
beforeEach(function (): void {
    config(['instituta.mcp.enabled' => true]);

    $this->brainPath = storage_path('framework/testing/changes-'.uniqid());
    File::copyDirectory(base_path('tests/Unit/Brain/Fixtures/native'), $this->brainPath);
    File::put($this->brainPath.'/rules/brand.md', "---\ntitle: Brand\narea: rules\n---\n\n# Brand\n\nThe brand.\n\n## Colours\n\nPrimary: teal.\n\n## Typography\n\nInter.\n");

    Carbon::setTestNow('2026-11-16 10:00:00');
    $otherOrganisation = Organisation::factory()->create();
    $otherSource = app(SourceRegistryService::class)->add($otherOrganisation, 'Other', SourceProviderEnum::Local, localPath: $this->brainPath, ref: null, isShared: true);
    app(SourceSyncService::class)->sync($otherSource->fresh());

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
        // History pruning advances the clock by four months while the authentication key remains valid.
        expiresAt: now()->addDays(180),
    );
    $this->headers = ['Authorization' => 'Bearer '.$created['plain']];
    $this->key = $created['key'];
});

afterEach(function (): void {
    Carbon::setTestNow();
    File::deleteDirectory($this->brainPath);
});

/**
 * Edits one section, adds a file and removes another, then syncs again an hour later.
 */
function changeTheBrain(): void
{
    $path = test()->brainPath;
    File::put($path.'/rules/brand.md', "---\ntitle: Brand\narea: rules\n---\n\n# Brand\n\nThe brand.\n\n## Colours\n\nPrimary: blue.\n\n## Typography\n\nInter.\n");
    File::put($path.'/rules/voice.md', "---\ntitle: Voice\narea: rules\n---\n\n# Voice\n\nCalm.\n");
    File::delete($path.'/decisions/one-repo.md');

    Carbon::setTestNow('2026-11-16 11:00:00');
    app(SourceSyncService::class)->sync(test()->source->fresh());
}

it('lists the items created, updated and removed since the previous sync', function (): void {
    $previousVersion = VaultVersion::query()->where('organisation_id', $this->organisation->id)->sole()->label;
    changeTheBrain();

    $changes = $this->getJson('/api/v1/changes?'.http_build_query(['scope' => $this->organisation->id, 'since' => $previousVersion]), $this->headers)
        ->assertOk()
        ->json('changes');

    $byKey = collect($changes)->keyBy('stable_key');

    expect($changes)->toHaveCount(3)
        ->and($byKey['rules/brand']['kind'])->toBe('updated')
        ->and($byKey['rules/brand']['changed_sections'])->toBe(['brand/colours'])
        ->and($byKey['rules/brand']['citation']['path'])->toBe('rules/brand.md')
        ->and($byKey['rules/voice']['kind'])->toBe('created')
        ->and($byKey['decisions/one-repo']['kind'])->toBe('removed')
        ->and($byKey['decisions/one-repo']['type'])->toBe('decision')
        ->and($byKey['rules/brand']['type'])->toBe('note')
        ->and($byKey['decisions/one-repo']['status'])->toBe('active');

    $sinceDate = $this->getJson('/api/v1/changes?'.http_build_query(['scope' => $this->organisation->id, 'since' => '2026-11-16T10:30:00Z']), $this->headers)
        ->json('changes');
    expect($sinceDate)->toHaveCount(3);

    expect(ItemChange::query()->whereNot('organisation_id', $this->organisation->id)->where('changed_at', '>', '2026-11-16 10:30:00')->count())->toBe(0);
});

it('includes legacy changes without a vault version on a date-based page', function (): void {
    $snapshot = VaultVersion::query()->where('organisation_id', $this->organisation->id)->sole();
    $change = ItemChange::query()->where('source_id', $this->source->id)->where('path', 'rules/brand.md')->sole();
    ItemChange::query()->insert([
        ...$change->getRawOriginal(),
        'id' => Str::uuid7()->toString(),
        'vault_version_id' => null,
        'changed_at' => '2026-11-16 11:00:00',
    ]);

    $arguments = ['scope' => $this->organisation->id, 'since' => '2026-11-16T10:30:00Z'];
    $this->getJson('/api/v1/changes?'.http_build_query($arguments), $this->headers)
        ->assertOk()->assertJsonPath('snapshot', $snapshot->label)
        ->assertJsonCount(1, 'changes')->assertJsonPath('changes.0.item', $change->item_id);

    $arguments['since'] = $snapshot->label;
    $this->getJson('/api/v1/changes?'.http_build_query($arguments), $this->headers)
        ->assertOk()->assertJsonCount(0, 'changes');
});

it('serves the last published brain in flight and after a disconnect, then publishes on the queued retry', function (): void {
    config(['queue.default' => 'database']);
    Notification::fake();
    Sleep::fake();
    Carbon::setTestNow('2026-11-16 11:00:00');
    $item = Item::query()->where('source_id', $this->source->id)->where('path', 'rules/brand.md')->sole();
    $removed = Item::query()->where('source_id', $this->source->id)->where('path', 'decisions/one-repo.md')->sole();
    $previous = VaultVersion::query()->where('organisation_id', $this->organisation->id)->sole();
    ItemAlias::query()->create([
        'item_id' => $removed->id,
        'source_id' => $removed->source_id,
        'organisation_id' => $removed->organisation_id,
        'path' => 'old-one-repo.md',
        'area' => $removed->area,
        'visibility' => $removed->visibility->value,
        'vault_version_id' => $previous->id,
    ]);
    File::put($this->brainPath.'/rules/brand.md', "# Brand\n\n## Colours\n\nPrimary: saffron.\n");
    File::put($this->brainPath.'/rules/new-note.md', '# New note');
    File::delete($this->brainPath.'/decisions/one-repo.md');
    $isDisconnected = true;
    $hasReadInFlight = false;
    $test = $this;

    Event::listen(TransactionCommitted::class, function () use ($test, $item, &$hasReadInFlight): void {
        if ($hasReadInFlight || ! VaultVersion::query()->where('sync_source_id', $item->source_id)->exists()
            || ! $item->sections()->where('body', 'like', '%saffron%')->exists()) {
            return;
        }

        $hasReadInFlight = true;
        $test->getJson('/api/v1/items/'.$item->id, $test->headers)
            ->assertOk()->assertSee('Primary: teal.')->assertDontSee('Primary: saffron.');
    });
    ItemRevision::creating(function (ItemRevision $revision) use ($item, &$isDisconnected): void {
        if ($isDisconnected && $revision->item_id === $item->id) {
            throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        }
    });

    SyncSourceJob::dispatch($this->source->id);
    $jobPayload = DB::table('jobs')->value('payload');
    $worker = app('queue.worker');
    $worker->runNextJob('database', 'default', new WorkerOptions);
    // The failed sync also queued its notice, which does not wait for the retry.
    $worker->runNextJob('database', 'default', new WorkerOptions);

    expect($hasReadInFlight)->toBeTrue();
    expect(Item::query()->find($removed->id))->toBeNull();
    expect(DB::table('jobs')->value('available_at'))->toBe(now()->addSeconds(90)->timestamp);
    expect(VaultVersion::query()->where('organisation_id', $this->organisation->id)->whereNotNull('sequence')->count())->toBe(1);
    $this->getJson('/api/v1/items/'.$item->id, $this->headers)->assertOk()->assertSee('Primary: teal.');
    $this->getJson('/api/v1/items/'.$removed->id, $this->headers)->assertOk();
    $this->getJson('/api/v1/items/old-one-repo.md', $this->headers)->assertOk()->assertJsonPath('id', $removed->id);
    $scope = 'scope='.$this->organisation->id;
    $this->getJson('/api/v1/items?'.$scope, $this->headers)->assertOk()->assertDontSee('New note');
    $this->getJson('/api/v1/search?'.$scope.'&q=teal', $this->headers)->assertOk()->assertSee('Primary: teal.');
    $this->getJson('/api/v1/context?'.$scope.'&q=teal', $this->headers)->assertOk()->assertJsonPath('snapshot', 'instituta@v1');
    $this->getJson('/api/v1/changes?'.$scope.'&since='.rawurlencode('2026-11-16T10:30:00Z'), $this->headers)
        ->assertOk()->assertJsonPath('changes', []);

    $isDisconnected = false;
    $this->travel(91)->seconds();
    $worker->runNextJob('database', 'default', new WorkerOptions);
    $worker->runNextJob('database', 'default', new WorkerOptions);

    expect(DB::table('jobs')->count())->toBe(0);
    expect(VaultVersion::query()->where('organisation_id', $this->organisation->id)->whereNotNull('sequence')->count())->toBe(2);
    $this->getJson('/api/v1/items/'.$item->id, $this->headers)->assertOk()->assertSee('Primary: saffron.');
    $this->getJson('/api/v1/items/'.$removed->id, $this->headers)->assertNotFound();
    $this->getJson('/api/v1/items/old-one-repo.md', $this->headers)->assertNotFound();
    $this->getJson('/api/v1/items?'.$scope, $this->headers)->assertOk()->assertSee('New note');

    Queue::connection('database')->pushRaw($jobPayload);
    $worker->runNextJob('database', 'default', new WorkerOptions);
    expect(VaultVersion::query()->where('organisation_id', $this->organisation->id)->whereNotNull('sequence')->count())->toBe(2);
});

it('records nothing when a forced sync finds nothing new', function (): void {
    $before = ItemChange::query()->count();
    $revisions = ItemRevision::query()->count();

    Carbon::setTestNow('2026-11-16 12:00:00');
    app(SourceSyncService::class)->sync($this->source->fresh());

    expect(ItemChange::query()->count())->toBe($before)
        ->and(ItemRevision::query()->count())->toBe($revisions);
});

it('keeps keyed items, citations and old-path aliases through a move in the same second', function (): void {
    File::put($this->brainPath.'/rules/keyed.md', "---\nstable_key: brand.guidelines\n---\n\n# Guidelines\n\nUse teal.\n");
    app(SourceSyncService::class)->sync($this->source->fresh());
    $item = Item::query()->where('source_id', $this->source->id)->where('stable_key', 'brand.guidelines')->sole();
    $uri = $item->citation()['uri'];
    $path = $this->brainPath.'/rules/';

    File::move($path.'keyed.md', $path.'renamed.md');
    app(SourceSyncService::class)->sync($this->source->fresh());

    expect($item->fresh()->path)->toBe('rules/renamed.md');
    foreach ([$uri, 'rules/keyed.md'] as $reference) {
        $this->getJson('/api/v1/items/'.$item->id.'?'.http_build_query(['reference' => $reference]), $this->headers)
            ->assertOk()->assertJsonPath('id', $item->id)->assertJsonPath('citation.uri', $uri);
    }

    $this->getJson('/api/v1/changes?scope='.$this->organisation->id.'&since=instituta@v2', $this->headers)
        ->assertOk()->assertJsonCount(1, 'changes')->assertJsonPath('changes.0.kind', 'moved')
        ->assertJsonPath('changes.0.previous_path', 'rules/keyed.md')->assertJsonPath('changes.0.citation.uri', $uri);
});

it('retains the original fallback key for an exact keyless move and subsequent edits', function (): void {
    $item = Item::query()->where('source_id', $this->source->id)->where('stable_key', 'rules/brand')->sole();
    $moved = $this->brainPath.'/rules/moved.md';
    File::move($this->brainPath.'/rules/brand.md', $moved);
    app(SourceSyncService::class)->sync($this->source->fresh());

    expect($item->fresh()->path)->toBe('rules/moved.md');
    File::append($moved, "\nRevise the brand statement.\n");
    app(SourceSyncService::class)->sync($this->source->fresh());

    $this->getJson('/api/v1/items/'.$item->id, $this->headers)->assertOk()
        ->assertJsonPath('stable_key', 'rules/brand')->assertSee('Revise the brand statement.');
});

it('pins old sections and their provenance across syncs, checks the credential and reauthorizes the item', function (): void {
    $item = Item::query()->where('source_id', $this->source->id)->where('stable_key', 'rules/brand')->sole();
    $session = $this->getJson('/api/v1/context?scope='.$this->organisation->id.'&q=teal', $this->headers)
        ->assertOk()->assertJsonPath('snapshot', 'instituta@v1')->json('session');
    changeTheBrain();

    $this->getJson('/api/v1/items/'.$item->id, $this->headers)->assertOk()->assertSee('Primary: blue.');
    foreach ([['session' => $session], ['as_of' => '2026-11-16T10:30:00Z']] as $selector) {
        $this->getJson('/api/v1/items/'.$item->id.'?'.http_build_query($selector), $this->headers)
            ->assertOk()->assertSee('Primary: teal.')->assertDontSee('Primary: blue.')->assertJsonStructure(['citation' => ['uri', 'revision_id']]);
    }

    $this->postJson('/api/v1/sections', ['session' => $session, 'sections' => [['item' => $item->citation()['uri'], 'anchor' => 'brand/colours']]], $this->headers)
        ->assertOk()->assertJsonPath('sections.0.section.body', "## Colours\nPrimary: teal.");

    $this->getJson('/api/v1/context?'.http_build_query(['scope' => $this->organisation->id, 'q' => 'teal', 'session' => $session]), $this->headers)
        ->assertOk()->assertJsonPath('snapshot', 'instituta@v1')->assertSee('Primary: teal.')->assertDontSee('Primary: blue.');

    $searchUrl = '/api/v1/search?'.http_build_query(['scope' => $this->organisation->id, 'q' => 'teal', 'session' => $session]);
    $connection = DB::connection();
    $connection->enableQueryLog();

    try {
        $this->getJson($searchUrl, $this->headers)
            ->assertOk()->assertJsonPath('results.0.id', $item->id)->assertSee('Primary: teal.');
        $membershipQueries = array_values(array_filter(array_column($connection->getQueryLog(), 'query'),
            static fn (string $sql): bool => str_contains($sql, 'vault_version_items')));
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    if ($connection->getDriverName() === 'mysql') {
        expect($membershipQueries)->toHaveCount(1)
            ->and($membershipQueries[0])->toStartWith('select `item_revisions`.`id` from');
    }

    $secondKey = app(CreateApiKeyAction::class)->execute(
        principal: $this->key->principal,
        name: 'another credential',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $this->organisation->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
    );
    $this->getJson('/api/v1/items/'.$item->id.'?session='.$session, ['Authorization' => 'Bearer '.$secondKey['plain']])
        ->assertNotFound()->assertJsonPath('error', 'not_found')
        ->assertJsonPath('message', 'Session unknown for this connection. Call instituta_context again without session to start a new one.');
    $freshSession = $this->getJson('/api/v1/context?scope='.$this->organisation->id.'&q=teal', ['Authorization' => 'Bearer '.$secondKey['plain']])
        ->assertOk()->json('session');
    expect($freshSession)->toBeString()->not->toBe($session);
    $this->getJson('/api/v1/items/'.$item->id.'?session=forged', $this->headers)
        ->assertUnprocessable()->assertJsonPath('error', 'validation_failed');

    request()->attributes->set('instituta.api_key', $this->key->fresh('principal'));
    request()->attributes->set('instituta.perimeter', app(BrainRequestScopeService::class)->fromApiKey($this->key->fresh('principal')));
    HttpBrainServer::tool(InstitutaReadTool::class, ['id' => $item->id, 'as_of' => 'instituta@v1'])
        ->assertOk()->assertSee('Primary: teal.');

    $item->fresh()->forceFill(['visibility' => VisibilityEnum::Restricted])->save();
    $this->getJson('/api/v1/items/'.$item->id.'?session='.$session, $this->headers)->assertNotFound();
    $this->getJson($searchUrl, $this->headers)->assertOk()->assertJsonPath('results', []);
});

it('batches pinned section UUIDs while rechecking access to each current item', function (): void {
    $brand = Item::query()->where('source_id', $this->source->id)->where('stable_key', 'rules/brand')->sole();
    $decision = Item::query()->where('source_id', $this->source->id)->where('stable_key', 'decisions/one-repo')->sole();
    $foreign = Item::query()->where('organisation_id', '!=', $this->organisation->id)->where('stable_key', 'rules/brand')->sole();
    $decisionAnchor = $decision->sections()->firstOrFail()->anchor;
    $decision->forceFill(['visibility' => VisibilityEnum::Restricted])->save();

    $connection = DB::connection();
    $connection->enableQueryLog();

    try {
        $this->postJson('/api/v1/sections', ['as_of' => 'instituta@v1', 'sections' => [
            ['item' => $brand->id, 'anchor' => 'brand/colours'],
            ['item' => $decision->id, 'anchor' => $decisionAnchor],
            ['item' => $foreign->id, 'anchor' => 'brand/colours'],
            ['item' => $brand->path, 'anchor' => 'brand/typography'],
        ]], $this->headers)->assertOk()
            ->assertJsonPath('sections.0.section.body', "## Colours\nPrimary: teal.")
            ->assertJsonPath('sections.1.error', 'not_found')
            ->assertJsonPath('sections.2.error', 'not_found')
            ->assertJsonPath('sections.3.section.body', "## Typography\nInter.");

        $grammar = $connection->getQueryGrammar();
        $batch = $grammar->wrap('item_id').' in (?, ?, ?)';
        $revisionQueries = array_column($connection->getQueryLog(), 'query');
        expect(array_filter($revisionQueries, static fn (string $sql): bool => str_contains($sql, 'vault_version_items')
            && str_contains($sql, $batch)))->toHaveCount(1);
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }
});

it('serves a freeze from a published revision and rolls back an invalid source publication', function (): void {
    $first = VaultVersion::query()->where('organisation_id', $this->organisation->id)->sole();
    $item = Item::query()->where('source_id', $this->source->id)->where('stable_key', 'rules/brand')->sole();
    changeTheBrain();

    ContextFreeze::factory()->create([
        'organisation_id' => $this->organisation->id,
        'vault_version_id' => $first->id,
        'frozen_by_principal_id' => $this->key->owner_principal_id,
    ]);
    $this->getJson('/api/v1/items/'.$item->id.'?as_of=instituta@v2', $this->headers)
        ->assertOk()->assertJsonPath('label', $first->label)->assertSee('Primary: teal.');

    File::put($this->brainPath.'/rules/collision.md', "---\nstable_key: rules/brand\n---\n\nDuplicate.");
    $report = app(SourceSyncService::class)->sync($this->source->fresh());

    expect($report['reason'])->toBe('sync_failed')
        ->and(VaultVersion::query()->where('organisation_id', $this->organisation->id)->count())->toBe(2)
        ->and($item->fresh()->path)->toBe('rules/brand.md');
});

it('carries unchanged sources into the next snapshot without rewriting their revisions', function (): void {
    $item = Item::query()->where('source_id', $this->source->id)->where('stable_key', 'rules/brand')->sole();
    $revision = ItemRevision::query()->where('item_id', $item->id)->sole();
    $secondSource = app(SourceRegistryService::class)->add($this->organisation, 'Second source', SourceProviderEnum::Local, localPath: $this->brainPath, ref: null, isShared: true);
    app(SourceSyncService::class)->sync($secondSource->fresh());

    $this->getJson('/api/v1/items/'.$item->id.'?as_of=instituta@v2', $this->headers)
        ->assertOk()->assertJsonPath('citation.revision_id', $revision->id);
    expect(ItemRevision::query()->where('item_id', $item->id)->count())->toBe(1);
});

it('expires sessions and prunes old memberships while preserving a freeze, a live session and the latest snapshot', function (): void {
    $initial = VaultVersion::query()->where('organisation_id', $this->organisation->id)->sole();
    $sync = app(SourceSyncService::class);

    for ($publication = 0; $publication < 3; $publication++) {
        $sync->sync($this->source->fresh());
    }

    $versions = VaultVersion::query()->where('organisation_id', $this->organisation->id)->orderBy('sequence')->get();
    $oldSession = AgentSession::factory()->create(['api_key_id' => $this->key->id, 'vault_version_id' => $initial->id]);
    Carbon::setTestNow('2027-03-16 10:00:00');

    $this->getJson('/api/v1/items/brand?session='.$oldSession->id, $this->headers)->assertNotFound();
    AgentSession::factory()->create(['api_key_id' => $this->key->id, 'vault_version_id' => $versions[2]->id]);
    ContextFreeze::factory()->create([
        'organisation_id' => $this->organisation->id,
        'vault_version_id' => $versions[1]->id,
        'frozen_by_principal_id' => $this->key->owner_principal_id,
    ]);

    $this->artisan('instituta:prune-vault-history', ['--dry-run' => true])
        ->expectsOutput('Would prune 1 sessions and 1 snapshots.')->assertSuccessful();
    expect($oldSession->fresh())->not->toBeNull()->and($initial->fresh()->pruned_at)->toBeNull();

    $this->artisan('instituta:prune-vault-history')->expectsOutput('Pruned 1 sessions and 1 snapshots.')->assertSuccessful();
    expect($oldSession->fresh())->toBeNull()->and($initial->fresh()->pruned_at)->not->toBeNull();
    expect(DB::table('vault_version_items')->where('vault_version_id', $initial->id)->exists())->toBeFalse();

    foreach ($versions->skip(1) as $retained) {
        expect(DB::table('vault_version_items')->where('vault_version_id', $retained->id)->exists())->toBeTrue();
    }

    $this->getJson('/api/v1/items/brand?as_of=instituta@v1', $this->headers)->assertNotFound();
    $this->artisan('instituta:prune-vault-history')->expectsOutput('Pruned 0 sessions and 0 snapshots.')->assertSuccessful();
});

it('pages the feed and never shows another tenant\'s changes', function (): void {
    $first = $this->getJson('/api/v1/changes?'.http_build_query(['scope' => $this->organisation->id, 'since' => '2026-01-01', 'limit' => 2]), $this->headers)
        ->assertOk();
    $initialCount = ItemChange::query()->where('organisation_id', $this->organisation->id)->count();

    expect($first->json('changes'))->toHaveCount(2)
        ->and($first->json('next_cursor'))->not->toBeNull();

    $rest = $this->getJson('/api/v1/changes?'.http_build_query(['scope' => $this->organisation->id, 'since' => '2026-01-01', 'cursor' => $first->json('next_cursor'), 'limit' => 200]), $this->headers)
        ->json('changes');

    $otherSourceId = Source::query()->whereNot('organisation_id', $this->organisation->id)->sole()->id;
    $all = [...$first->json('changes'), ...$rest];
    expect($all)->toHaveCount($initialCount)
        ->and(array_unique(array_column(array_column($all, 'citation'), 'source')))->not->toContain($otherSourceId);
});

it('refuses a bad since and an unknown version', function (): void {
    $this->getJson('/api/v1/changes?'.http_build_query(['scope' => $this->organisation->id, 'since' => 'last tuesday-ish!!']), $this->headers)
        ->assertUnprocessable()
        ->assertJsonPath('error', 'validation_failed');

    $this->getJson('/api/v1/changes?'.http_build_query(['scope' => $this->organisation->id, 'since' => 'instituta@v999']), $this->headers)
        ->assertNotFound()
        ->assertJsonPath('error', 'not_found');
});

it('seeks beyond hidden candidates during a published fallback', function (): void {
    $firstChange = ItemChange::query()->where('organisation_id', $this->organisation->id)->orderBy('id')->firstOrFail();
    $template = $firstChange->getRawOriginal();
    $hiddenChanges = [];
    for ($position = 0; $position < 80; $position++) {
        $hiddenChanges[] = [
            ...$template,
            'id' => Str::uuid7()->toString(),
            'visibility' => VisibilityEnum::Restricted->value,
        ];
    }
    ItemChange::query()->insert($hiddenChanges);
    $visibleId = Str::uuid7()->toString();
    ItemChange::query()->insert([...$template, 'id' => $visibleId]);
    VaultVersion::query()->create([
        'organisation_id' => $this->organisation->id,
        'label' => 'draft',
        'sync_source_id' => $this->source->id,
        'source_commits' => [],
    ]);

    DB::enableQueryLog();
    try {
        $this->getJson('/api/v1/changes?'.http_build_query([
            'scope' => $this->organisation->id,
            'since' => '2026-01-01',
            'cursor' => ItemChange::query()->where('organisation_id', $this->organisation->id)
                ->where('id', '<', $hiddenChanges[0]['id'])->orderByDesc('id')->value('id'),
        ]), $this->headers)->assertOk()->assertJsonCount(1, 'changes')->assertJsonPath('next_cursor', null);
        $queries = collect(DB::getQueryLog())->pluck('query');
    } finally {
        DB::disableQueryLog();
    }

    $candidatePages = $queries->filter(static fn (string $sql): bool => str_contains($sql, 'published_item_changes') && str_contains($sql, 'limit 257'));
    expect($candidatePages)->toHaveCount(1);
});

it('resumes a product changes feed across ten thousand invisible changes', function (): void {
    $company = Company::factory()->for($this->organisation)->create();
    $product = Product::factory()->for($company)->create(['inherits_from_parent' => true]);
    $principal = Principal::factory()->for($this->organisation)->create();
    createBrainGrant([
        'principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $product->id,
        'role' => RoleEnum::Member, 'max_visibility' => VisibilityEnum::Internal,
    ]);
    $credential = app(CreateApiKeyAction::class)->execute(
        $principal, 'sparse-feed', ScopeTypeEnum::Product, $product->id, RoleEnum::Member, VisibilityEnum::Internal,
        expiresAt: now()->addDay(),
    );
    $headers = ['Authorization' => 'Bearer '.$credential['plain']];

    $change = ItemChange::query()->where('source_id', $this->source->id)->where('path', 'rules/brand.md')->sole();
    $template = [...$change->getRawOriginal(), 'changed_at' => '2026-11-16 11:00:00'];
    $otherProduct = Product::factory()->for($company)->create();
    $otherScope = ['organisation_id' => $this->organisation->id, 'company_id' => $company->id, 'product_id' => $otherProduct->id];
    $otherSource = Source::factory()->create([...$otherScope, 'scope_type' => ScopeTypeEnum::Product, 'is_shared' => false]);
    $otherItem = Item::factory()->for($otherSource)->create($otherScope);
    $disjoint = [...$template, ...$otherScope, 'source_id' => $otherSource->id, 'item_id' => $otherItem->id];
    for ($batch = 0; $batch < 250; $batch++) {
        $hidden = [];
        for ($position = 0; $position < 40; $position++) {
            $hidden[] = [...$disjoint, 'id' => Str::uuid7()->toString()];
        }
        ItemChange::query()->insert($hidden);
    }
    ItemChange::query()->insert([...$template, 'id' => Str::uuid7()->toString()]);

    $since = '2026-11-16T10:30:00Z';
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $first = $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'instituta_changes', 'arguments' => ['since' => $since]],
        ], [...$headers, 'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0]])->assertOk()
            ->assertJsonCount(0, 'result.structuredContent.changes');
        $candidatePages = collect(DB::getQueryLog())->pluck('query')->filter(
            static fn (string $sql): bool => str_contains($sql, 'published_item_changes') && str_contains($sql, 'limit 257'),
        );
        expect($candidatePages->count())->toBeGreaterThan(0)->toBeLessThanOrEqual(4);
    } finally {
        DB::disableQueryLog();
    }

    $cursor = $first->json('result.structuredContent.next_cursor');
    expect($cursor)->toBeString()->and(Str::isUuid($cursor))->toBeFalse();
    $seen = [];
    $items = [];
    for ($page = 0; $cursor !== null && $page < 40; $page++) {
        expect($seen)->not->toContain($cursor);
        $seen[] = $cursor;
        $result = $this->getJson('/api/v1/changes?'.http_build_query(['scope' => $product->id, 'since' => $since, 'cursor' => $cursor]), $headers)
            ->assertOk()->json();
        $cursor = $result['next_cursor'];
        array_push($items, ...array_column($result['changes'], 'item'));
    }
    expect($cursor)->toBeNull()->and($items)->toBe([$change->item_id]);

    $this->getJson('/api/v1/changes?'.http_build_query(['scope' => $product->id, 'since' => $since, 'cursor' => 'changes.invalid']), $headers)
        ->assertUnprocessable()->assertJsonPath('error', 'validation_failed');
});

it('notes an empty reserved area on the brain map', function (): void {
    $organisation = Organisation::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $organisation->id, 'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Internal]);
    $plain = app(CreateApiKeyAction::class)->execute(
        principal: $principal, name: 'map', scopeType: ScopeTypeEnum::Organisation, scopeId: $organisation->id,
        role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Internal, expiresAt: now()->addDay(),
    )['plain'];

    $map = $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read', 'params' => ['uri' => 'instituta://map'],
    ], ['Authorization' => 'Bearer '.$plain, 'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0]])
        ->assertOk()->json('result.contents.0.text');
    $areas = collect(json_decode($map, true, flags: JSON_THROW_ON_ERROR)['areas'])->keyBy('area');

    expect($areas['rules']['empty'])->toBeTrue()
        ->and($areas['rules']['note'])->toContain('subject areas')
        ->and($areas['notes']['empty'])->toBeTrue()
        ->and($areas['notes'])->not->toHaveKey('note');
});

it('serves the change feed over MCP', function (): void {
    changeTheBrain();
    request()->attributes->set('instituta.api_key', $this->key->fresh('principal'));
    request()->attributes->set('instituta.perimeter', app(BrainRequestScopeService::class)->fromApiKey($this->key->fresh('principal')));

    HttpBrainServer::tool(InstitutaChangesTool::class, ['since' => '2026-11-16T10:30:00Z'])
        ->assertOk()
        ->assertSee(['rules/voice', 'removed', 'brand/colours']);

    HttpBrainServer::tool(InstitutaChangesTool::class, ['since' => 'not a date'])->assertHasErrors(['[validation_failed]']);
    HttpBrainServer::tool(InstitutaChangesTool::class, [])->assertHasErrors(['[validation_failed]']);
    HttpBrainServer::tool(InstitutaChangesTool::class, ['since' => '2026-11-16T10:30:00Z', 'product_id' => 42])
        ->assertHasErrors(['[validation_failed]']);
});

it('includes a removed decision on the page that advances the snapshot', function (): void {
    $previousVersion = VaultVersion::query()->where('organisation_id', $this->organisation->id)->sole()->label;
    changeTheBrain();
    $latest = VaultVersion::query()->where('organisation_id', $this->organisation->id)->orderByDesc('sequence')->first();

    $page = $this->getJson('/api/v1/changes?'.http_build_query([
        'scope' => $this->organisation->id, 'since' => $previousVersion, 'type' => 'decision',
    ]), $this->headers)->assertOk()->json();

    expect($page['snapshot'])->toBe($latest?->label)
        ->and(collect($page['changes'])->keyBy('stable_key')['decisions/one-repo']['kind'])->toBe('removed');

    $tools = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
        ...$this->headers, 'Accept' => 'application/json, text/event-stream',
    ])->assertOk()->json('result.tools');
    expect(collect($tools)->firstWhere('name', 'instituta_changes')['inputSchema']['properties'])
        ->toHaveKeys(['type', 'kind', 'session']);
    expect(collect($page['changes'])->firstWhere('stable_key', 'decisions/one-repo')['type'])->toBe('decision');
});

it('filters the feed by type and kind and rejects an invalid kind', function (): void {
    $previousVersion = VaultVersion::query()->where('organisation_id', $this->organisation->id)->sole()->label;
    changeTheBrain();
    $since = '2026-11-16T10:30:00Z';

    $notes = $this->getJson('/api/v1/changes?'.http_build_query([
        'scope' => $this->organisation->id, 'since' => $since, 'type' => 'note',
    ]), $this->headers)->assertOk()->json('changes');

    expect(array_column($notes, 'stable_key'))->toEqualCanonicalizing(['rules/brand', 'rules/voice']);

    $removed = $this->getJson('/api/v1/changes?'.http_build_query([
        'scope' => $this->organisation->id, 'since' => $since, 'kind' => 'removed',
    ]), $this->headers)->assertOk()->json('changes');

    expect($removed)->toHaveCount(1)
        ->and($removed[0]['stable_key'])->toBe('decisions/one-repo')
        ->and($removed[0]['type'])->toBe('decision');

    $this->getJson('/api/v1/changes?'.http_build_query([
        'scope' => $this->organisation->id, 'since' => $since, 'kind' => 'bogus',
    ]), $this->headers)->assertUnprocessable()->assertJsonPath('error', 'validation_failed');

    request()->attributes->set('instituta.api_key', $this->key->fresh('principal'));
    request()->attributes->set('instituta.perimeter', app(BrainRequestScopeService::class)->fromApiKey($this->key->fresh('principal')));
    HttpBrainServer::tool(InstitutaChangesTool::class, ['since' => $since, 'kind' => 'bogus'])->assertHasErrors(['[validation_failed]']);
});

it('backfills type on a removed tombstone when the item row is gone', function (): void {
    $previousVersion = VaultVersion::query()->where('organisation_id', $this->organisation->id)->sole()->label;
    changeTheBrain();
    $tombstone = ItemChange::query()->where('stable_key', 'decisions/one-repo')->where('kind', ItemChangeKindEnum::Removed)->orderByDesc('changed_at')->firstOrFail();
    ItemChange::query()->whereKey($tombstone->id)->update(['type' => null]);

    DB::statement('UPDATE item_changes SET type = (SELECT type FROM items WHERE items.id = item_changes.item_id) WHERE type IS NULL');
    DB::statement('UPDATE item_changes SET type = (
            SELECT item_revisions.type FROM item_revisions
            WHERE item_revisions.id = COALESCE(item_changes.to_revision_id, item_changes.from_revision_id)
        ) WHERE type IS NULL AND COALESCE(item_changes.to_revision_id, item_changes.from_revision_id) IS NOT NULL');
    DB::statement('UPDATE item_changes SET type = (
            SELECT item_revisions.type FROM item_revisions
            WHERE item_revisions.item_id = item_changes.item_id
            ORDER BY item_revisions.created_at DESC LIMIT 1
        ) WHERE type IS NULL');

    expect($tombstone->fresh()->type)->toBe('decision');

    $filtered = $this->getJson('/api/v1/changes?'.http_build_query([
        'scope' => $this->organisation->id, 'since' => $previousVersion, 'type' => 'decision',
    ]), $this->headers)->assertOk()->json('changes');

    expect(collect($filtered)->pluck('stable_key'))->toContain('decisions/one-repo');
});

it('omits native task records but keeps git tasks paths', function (): void {
    $vault = VaultVersion::query()->where('organisation_id', $this->organisation->id)->orderByDesc('sequence')->firstOrFail();
    $native = app(ProvisionNativeSourceAction::class)->execute($this->organisation);
    $templateRow = ItemChange::query()->where('organisation_id', $this->organisation->id)->orderBy('id')->firstOrFail()->getRawOriginal();

    foreach ([
        ['tasks/native-wip.md', $native->id, 'tasks/native-wip'],
        ['tasks/from-git.md', $this->source->id, 'tasks/from-git'],
    ] as [$path, $sourceId, $stableKey]) {
        ItemChange::query()->insert([
            ...$templateRow,
            'id' => Str::uuid7()->toString(),
            'source_id' => $sourceId,
            'path' => $path,
            'stable_key' => $stableKey,
            'kind' => ItemChangeKindEnum::Created->value,
            'vault_version_id' => $vault->id,
            'changed_at' => '2026-11-16 12:00:00',
        ]);
    }

    $keys = array_column($this->getJson('/api/v1/changes?'.http_build_query([
        'scope' => $this->organisation->id, 'since' => '2026-11-16T11:30:00Z',
    ]), $this->headers)->assertOk()->json('changes'), 'stable_key');

    expect($keys)->toContain('tasks/from-git')->not->toContain('tasks/native-wip');
});

it('defaults product_id from a session context and refuses another key session', function (): void {
    $company = Company::factory()->for($this->organisation)->create();
    $selected = Product::factory()->for($company)->create();
    $otherProduct = Product::factory()->for($company)->create();
    Setting::query()->firstOrCreate(ResetLegacySourceSharingAction::marker(), ['value' => true]);
    $previousVersion = VaultVersion::query()->where('organisation_id', $this->organisation->id)->sole()->label;
    $sources = app(SourceRegistryService::class);

    foreach ([
        'session-selected' => $selected->id,
        'session-other' => $otherProduct->id,
    ] as $name => $productId) {
        $directory = $this->brainPath.'/'.$name;
        File::ensureDirectoryExists($directory);
        File::put($directory.'/'.$name.'.md', "# {$name}\n\nFixture.\n");
        $source = $sources->add($this->organisation, $name, SourceProviderEnum::Local, localPath: $directory, ref: null,
            isShared: false, scopeType: ScopeTypeEnum::Product, companyId: $company->id, productId: $productId);
        app(SourceSyncService::class)->sync($source->fresh());
    }

    $vault = VaultVersion::query()->where('organisation_id', $this->organisation->id)->orderByDesc('sequence')->firstOrFail();
    $session = AgentSession::factory()->create([
        'api_key_id' => $this->key->id,
        'vault_version_id' => $vault->id,
        'context_product_id' => $selected->id,
    ]);

    $sessionScoped = $this->getJson('/api/v1/changes?'.http_build_query([
        'scope' => $this->organisation->id, 'since' => $previousVersion, 'session' => $session->id,
    ]), $this->headers)->assertOk()->json('changes');

    expect(array_column($sessionScoped, 'stable_key'))->toBe(['session-selected']);

    $explicit = $this->getJson('/api/v1/changes?'.http_build_query([
        'scope' => $this->organisation->id, 'since' => $previousVersion,
        'session' => $session->id, 'product_id' => $otherProduct->id,
    ]), $this->headers)->assertOk()->json('changes');

    expect(array_column($explicit, 'stable_key'))->toBe(['session-other']);

    $foreignPrincipal = Principal::factory()->create(['organisation_id' => $this->organisation->id]);
    createBrainGrant(['principal_id' => $foreignPrincipal->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $this->organisation->id, 'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Internal]);
    $foreignKey = app(CreateApiKeyAction::class)->execute(
        principal: $foreignPrincipal,
        name: 'other agent',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $this->organisation->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Internal,
        expiresAt: now()->addDay(),
    )['plain'];

    $this->getJson('/api/v1/changes?'.http_build_query([
        'scope' => $this->organisation->id, 'since' => $previousVersion, 'session' => $session->id,
    ]), ['Authorization' => 'Bearer '.$foreignKey])->assertNotFound();
});

it('scopes an organisation key changes feed to the selected product and inherited sources', function (): void {
    $company = Company::factory()->for($this->organisation)->create();
    $otherCompany = Company::factory()->for($this->organisation)->create();
    $product = Product::factory()->for($company)->create(['inherits_from_parent' => true]);
    $sibling = Product::factory()->for($company)->create();
    Setting::query()->firstOrCreate(ResetLegacySourceSharingAction::marker(), ['value' => true]);
    $previousVersion = VaultVersion::query()->where('organisation_id', $this->organisation->id)->sole()->label;

    $sources = app(SourceRegistryService::class);
    foreach ([
        'selected' => [ScopeTypeEnum::Product, $company->id, $product->id, false],
        'sibling' => [ScopeTypeEnum::Product, $company->id, $sibling->id, false],
        'parent' => [ScopeTypeEnum::Company, $company->id, null, false],
        'unrelated' => [ScopeTypeEnum::Company, $otherCompany->id, null, false],
        'shared' => [ScopeTypeEnum::Company, $otherCompany->id, null, true],
    ] as $name => [$scope, $companyId, $productId, $isShared]) {
        $directory = $this->brainPath.'/'.$name;
        File::ensureDirectoryExists($directory);
        File::put($directory.'/'.$name.'.md', "# Changes in {$name}\n\nA sync fixture.\n");
        $source = $sources->add($this->organisation, $name, SourceProviderEnum::Local, localPath: $directory, ref: null,
            isShared: $isShared, scopeType: $scope, companyId: $companyId, productId: $productId);
        app(SourceSyncService::class)->sync($source->fresh());
    }

    $arguments = ['since' => $previousVersion, 'product_id' => $product->id];
    $rest = fn (array $filters): array => $this->getJson('/api/v1/changes?'.http_build_query([
        'scope' => $this->organisation->id, ...$filters,
    ]), $this->headers)->assertOk()->json('changes');
    $mcp = fn (): array => $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'instituta_changes', 'arguments' => $arguments],
    ], [...$this->headers, 'Accept' => 'application/json, text/event-stream'])->assertOk()->json('result.structuredContent.changes');

    expect(array_column($rest(['since' => $previousVersion]), 'stable_key'))->toContain('unrelated');
    foreach ([$rest($arguments), $mcp()] as $changes) {
        expect(array_column($changes, 'stable_key'))->toEqualCanonicalizing(['selected', 'parent', 'shared']);
    }

    $product->update(['inherits_from_parent' => false]);
    foreach ([$rest($arguments), $mcp()] as $changes) {
        expect(array_column($changes, 'stable_key'))->toBe(['selected']);
    }
});

it('requires both operator approval and a source declaration to put content in rules', function (): void {
    $manifestPath = $this->brainPath.'/instituta.json';
    $manifest = json_decode(File::get($manifestPath), true, flags: JSON_THROW_ON_ERROR);
    $manifest['trust_level'] = 'authoritative';
    File::put($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
    File::put($this->brainPath.'/rules/review.md', <<<'MARKDOWN'
        ---
        title: Review
        severity: must
        summary: Review the rollout.
        ---
        # Review

        Review the rollout.
        MARKDOWN);
    File::put($this->brainPath.'/rules/conditional.md', <<<'MARKDOWN'
        ---
        title: Conditional review
        severity: should
        applies_to:
          paths: ['app/**/*.php']
        ---
        # Conditional review

        Review PHP changes.
        MARKDOWN);
    File::put($this->brainPath.'/rules/invalid.md', <<<'MARKDOWN'
        ---
        title: Invalid review
        severity: must
        applies_to:
          paths: app/**/*.php
        ---
        # Invalid review

        This malformed rule is evidence only.
        MARKDOWN);

    $sync = app(SourceSyncService::class);
    $report = $sync->sync($this->source->fresh());
    $context = '/api/v1/context?scope='.$this->organisation->id.'&q=rollout';
    $this->getJson($context, $this->headers)->assertOk()->assertJsonCount(0, 'rules')
        ->assertJsonPath('sections.0.trust', 'untrusted');
    expect(array_column($report['issues'], 'code'))->toContain('invalid_rule_applicability');

    $this->artisan('instituta:source-trust', ['source' => $this->source->id, 'level' => 'authoritative'])->assertSuccessful();
    $sync->sync($this->source->fresh());
    $item = Item::query()->where('source_id', $this->source->id)->where('stable_key', 'rules/review')->sole();
    $pinned = $this->getJson($context, $this->headers)->assertOk()->assertJsonCount(1, 'rules')
        ->assertJsonPath('rules.0.item', $item->id)
        ->assertJsonPath('rules.0.severity', 'must')
        ->assertJsonPath('rules.0.trust', 'authoritative')->json('session');

    $conditional = Item::query()->where('source_id', $this->source->id)->where('stable_key', 'rules/conditional')->sole();
    $this->getJson('/api/v1/items/'.$conditional->id, $this->headers)->assertOk()
        ->assertJsonPath('applies_to.paths.0', 'app/**/*.php')
        ->assertJsonPath('severity', 'should')->assertJsonPath('trust', 'authoritative');

    $this->artisan('instituta:source-trust', ['source' => $this->source->id, 'level' => 'reference'])->assertSuccessful();
    $this->getJson($context.'&session='.$pinned, $this->headers)->assertOk()
        ->assertJsonCount(0, 'rules')->assertJsonPath('sections.0.trust', 'untrusted');
    $this->getJson('/api/v1/items/'.$item->id.'?session='.$pinned, $this->headers)->assertOk()
        ->assertJsonPath('trust', 'untrusted')->assertJsonMissingPath('severity')->assertJsonMissingPath('frontmatter.severity');
});

it('preserves relation provenance and keeps unknown predicates out of the graph', function (): void {
    File::put($this->brainPath.'/rules/linked.md', <<<'MARKDOWN'
        ---
        title: Linked rule
        relations:
          - relation: depends_on
            target: rules/brand
          - relation: invented_predicate
            target: rules/brand
        ---
        # Linked rule

        See [the brand](brand.md).
        MARKDOWN);

    $report = app(SourceSyncService::class)->sync($this->source->fresh());

    $item = Item::query()->where('source_id', $this->source->id)->where('stable_key', 'rules/linked')->sole();
    $edges = $this->getJson('/api/v1/items/'.$item->id.'/neighbours', $this->headers)
        ->assertOk()->assertJsonCount(2, 'edges')->json('edges');
    $byRelation = collect($edges)->keyBy('relation');

    expect(array_column($report['issues'], 'code'))->toContain('invalid_relation')
        ->and($byRelation['depends_on']['origin'])->toBe('explicit')
        ->and($byRelation['links_to']['origin'])->toBe('derived')
        ->and($byRelation['depends_on']['trust'])->toBe('untrusted');
});
