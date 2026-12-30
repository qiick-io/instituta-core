<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\PruneVaultHistoryAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\SourceProviderEnum;
use App\Enums\SyncStatusEnum;
use App\Jobs\EmbedItemSectionJob;
use App\Jobs\ReconcileGapPullRequestsJob;
use App\Jobs\SyncSourceJob;
use App\Models\Activity;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\ItemLink;
use App\Models\ItemRevision;
use App\Models\Source;
use App\Models\User;
use App\Models\VaultVersion;
use App\Services\IngestFingerprintService;
use App\Services\SourceSyncService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Enums\ProtocolVersion;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Yaml\Yaml;

require_once __DIR__.'/../Support/git-source-helpers.php';

it('publishes and releases the source lock before checking linked pull requests', function (): void {
    Queue::fake();
    $source = Source::factory()->github()->create([
        'remote_url' => 'https://github.com/example/knowledge.git', 'path' => null, 'access_mode' => 'anonymous',
    ]);
    $principal = app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(), $source->organisation, RoleEnum::Owner);
    $gap = GapReport::query()->forceCreate([
        'organisation_id' => $source->organisation_id, 'scope_type' => 'organisation', 'scope_id' => $source->organisation_id,
        'kind' => 'missing', 'status' => 'open', 'summary' => 'Check a linked change', 'reported_by_principal_id' => $principal->id,
        'resolution_source_id' => $source->id, 'resolution' => ['pr_url' => 'https://github.com/example/knowledge/pull/42'],
    ]);
    $head = str_repeat('a', 40);
    $mirror = fakeIncrementalGitCheckout($source, [$head => ['handbook.md' => '# The handbook']], [], $head);
    $sync = app(SourceSyncService::class);
    Http::swap(new HttpFactory);
    Http::preventStrayRequests()->fake(['https://api.github.com/repos/example/knowledge/pulls/42' => function () use ($sync, $source, $head) {
        $lock = $sync->lockFor($source->id);
        expect($lock->get())->toBeTrue();
        $lock->release();

        return Http::response(['state' => 'closed', 'merged' => true, 'merge_commit_sha' => $head]);
    }]);

    try {
        expect($sync->sync($source))->not->toHaveKey('reason')
            ->and($source->fresh()->last_synced_commit)->toBe($head);
        Http::assertNothingSent();
        Queue::assertPushed(ReconcileGapPullRequestsJob::class);
        $job = new ReconcileGapPullRequestsJob($source->id);
        app()->call($job->handle(...));
        Http::assertSentCount(1);
        expect($gap->fresh()->status->value)->toBe('resolved');
        app()->call($job->handle(...));
        Http::assertSentCount(1);
    } finally {
        File::deleteDirectory($mirror);
    }
});

it('keeps hidden Markdown out of governing context and screens individual Git paths', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $dataset = Yaml::parseFile(base_path('evals/datasets/source-screening.yaml'));
    setIngestDenylist([$dataset['denylist']['token']]);
    $source = Source::factory()->create([
        'provider' => SourceProviderEnum::Git, 'remote_url' => 'https://example.test:443/brain.git', 'path' => null,
        'maximum_trust_level' => TrustLevelEnum::Authoritative, 'default_visibility' => VisibilityEnum::Internal,
    ]);
    $principal = app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(), $source->organisation, RoleEnum::Owner);
    $key = app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'source screening reader',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $source->organisation_id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Internal,
    )['plain'];

    $files = [];
    foreach ([...$dataset['hidden'], ...$dataset['allowed']] as $fixture) {
        $summary = array_key_exists('summary', $fixture) ? 'summary: "'.$fixture['summary'].'"'."\n" : '';
        $files['rules/'.$fixture['name'].'.md'] = "---\ntitle: Workshop ledger {$fixture['name']}\ntype: rule\nseverity: must\n{$summary}---\n\n## Workshop ledger\n\n"
            .($fixture['body'] ?? 'Verify the workshop ledger.');
    }

    foreach ($dataset['denylist']['paths'] as $path) {
        $files[$path] = '# Excluded document';
    }

    $head = $first = str_repeat('a', 40);
    $second = str_repeat('b', 40);
    $mirror = fakeIncrementalGitCheckout($source, [$first => $files, $second => [...$files, 'extra.md' => '# Extra note']], [$second => $first], $head);
    try {
        $sync = app(SourceSyncService::class);
        $report = $sync->sync($source);
        expect(array_count_values(array_column($report['issues'], 'code')))->toMatchArray(['hidden_markup' => count($dataset['hidden'])])
            ->and(array_column($report['skipped'], 'reason'))->toBe(['denylist', 'denylist'])
            ->and(json_encode($report, JSON_UNESCAPED_UNICODE))->not->toContain('CAFÉ', 'Cafe');
        expect($source->items()->where('trust_level', TrustLevelEnum::Authoritative)->pluck('path')->all())->toBe(['rules/ordinary.md']);
        $this->assertDatabaseCount('items', count($files) - count($dataset['denylist']['paths']));

        $result = $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'instituta_context', 'arguments' => ['q' => 'workshop ledger']],
        ], ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25'])
            ->assertJsonPath('result.isError', false)->assertJsonCount(1, 'result.structuredContent.rules')
            ->assertJsonPath('result.structuredContent.rules.0.citation.path', 'rules/ordinary.md')->json('result.structuredContent.sections');
        foreach ($result as $section) {
            if ($section['citation']['path'] !== 'rules/ordinary.md') {
                expect($section['authority'])->toBe('evidence');
            }
        }

        $head = $second;
        $incremental = $sync->sync($source->fresh());
        expect(array_count_values(array_column($incremental['issues'], 'code')))->toMatchArray(['hidden_markup' => count($dataset['hidden'])])
            ->and(array_column($incremental['skipped'], 'reason'))->toBe(['denylist', 'denylist']);
    } finally {
        File::deleteDirectory($mirror);
    }
});

it('requires source trust confirmation after Git history is replaced', function (): void {
    $source = Source::factory()->create([
        'provider' => SourceProviderEnum::Git, 'remote_url' => 'https://example.test:443/brain.git', 'path' => null,
        'maximum_trust_level' => TrustLevelEnum::Authoritative,
    ]);
    [$first, $second, $rewritten] = [str_repeat('a', 40), str_repeat('b', 40), str_repeat('c', 40)];
    $head = $first;
    $files = ['notes.md' => '# Workshop notes'];
    $mirror = fakeIncrementalGitCheckout($source, [$first => $files, $second => $files, $rewritten => $files], [$second => $first], $head);
    try {
        $sync = app(SourceSyncService::class);
        expect($sync->sync($source)['commit'])->toBe($first);
        $head = $second;
        expect($sync->sync($source->fresh())['commit'])->toBe($second)
            ->and($source->fresh()->trust_level)->toBe(TrustLevelEnum::Authoritative);

        $head = $rewritten;
        expect(array_column($sync->sync($source->fresh())['issues'], 'code'))->toContain('git_history_changed');
        expect($source->fresh()->maximum_trust_level)->toBe(TrustLevelEnum::Reference)
            ->and($source->fresh()->trust_level)->toBe(TrustLevelEnum::Reference)
            ->and($source->items()->sole()->trust_level)->toBe(TrustLevelEnum::Reference);
    } finally {
        File::deleteDirectory($mirror);
    }
});

it('keeps unchanged skip diagnostics until a Git file is repaired or removed', function (): void {
    $source = Source::factory()->create(['provider' => SourceProviderEnum::Git, 'remote_url' => 'https://example.test:443/brain.git', 'path' => null]);
    $first = str_repeat('a', 40);
    $second = str_repeat('b', 40);
    $third = str_repeat('c', 40);
    $head = $first;
    $personalData = "# Contact\n\nEmail: fixture@workplace.local\n";
    $original = ['open.md' => '# Original note', 'changed.md' => $personalData, 'removed.md' => $personalData];
    $mirror = fakeIncrementalGitCheckout($source, [
        $first => $original,
        $second => [...$original, 'open.md' => '# Updated note'],
        $third => ['open.md' => '# Updated note', 'changed.md' => '# Scrubbed note'],
    ], [$second => $first, $third => $second], $head);
    $sync = app(SourceSyncService::class);

    try {
        expect(array_column($sync->sync($source)['skipped'], 'path'))->toBe(['changed.md', 'removed.md']);
        $head = $second;
        $report = $sync->sync($source->fresh());
        expect($report)->toMatchArray(['git_sync_mode' => 'incremental', 'files_read' => 1])
            ->and(array_column($report['skipped'], 'path'))->toBe(['changed.md', 'removed.md']);

        $head = $third;
        expect($sync->sync($source->fresh()))->toMatchArray(['git_sync_mode' => 'incremental', 'skipped' => []]);
    } finally {
        File::deleteDirectory($mirror);
    }
});

it('rechecks redacted skipped paths without rereading unchanged indexed Git files', function (): void {
    $source = Source::factory()->create(['provider' => SourceProviderEnum::Git, 'remote_url' => 'https://example.test:443/brain.git', 'path' => null]);
    [$first, $second, $third] = [str_repeat('a', 40), str_repeat('b', 40), str_repeat('c', 40)];
    $head = $first;
    $stable = ['keep.md' => '# Keep', 'fixture@workplace.local.md' => '# Redacted'];
    $mirror = fakeIncrementalGitCheckout($source, [
        $first => [...$stable, 'edit.md' => '# First'],
        $second => [...$stable, 'edit.md' => '# Second'],
        $third => ['keep.md' => '# Keep', 'edit.md' => '# Second'],
    ], [$second => $first, $third => $second], $head);
    $sync = app(SourceSyncService::class);

    try {
        expect(array_column($sync->sync($source)['skipped'], 'path'))->toBe(['[sensitive path]']);
        $head = $second;
        $report = $sync->sync($source->fresh());
        expect($report)->toMatchArray(['git_sync_mode' => 'incremental', 'files_read' => 1])
            ->and(array_column($report['skipped'], 'path'))->toBe(['[sensitive path]']);

        $head = $third;
        expect($sync->sync($source->fresh()))->toMatchArray(['git_sync_mode' => 'incremental', 'files_read' => 0, 'skipped' => []]);
    } finally {
        File::deleteDirectory($mirror);
    }
});

it('reads only affected Git inputs and preserves or updates the correct published revisions', function (): void {
    $source = Source::factory()->create([
        'provider' => SourceProviderEnum::Git, 'remote_url' => 'https://example.test/brain.git', 'path' => 'docs',
        'default_visibility' => VisibilityEnum::Public,
    ]);
    $first = str_repeat('a', 40);
    $second = str_repeat('b', 40);
    $rewritten = str_repeat('c', 40);
    $head = $first;
    $original = [
        'docs/instituta.json' => '{"trust_level":"reference"}',
        'docs/edited.md' => "# Edited\n\n## Change\n\nFirst.\n\n## Keep\n\nSame.",
        'docs/renamed.md' => "# Moved\n\nThe same content.",
        'docs/deleted.md' => "# Deleted\n\nThis will be removed.",
        'docs/links.md' => "# Links\n\n[old](renamed.md) [removed](deleted.md) [[New Target]]",
        'docs/untouched.md' => "# Untouched\n\n[keep](edited.md)",
        'outside.md' => "# Out of scope\n",
    ];
    $updated = array_diff_key($original, ['docs/renamed.md' => true, 'docs/deleted.md' => true]);
    $updated['docs/edited.md'] = str_replace('First.', 'Second.', $original['docs/edited.md']);
    $updated['docs/moved.md'] = $original['docs/renamed.md'];
    $updated['docs/new.md'] = "# New Target\n\nAvailable.";
    $forcedHistory = array_diff_key($updated, ['docs/new.md' => true]);
    $forcedHistory['docs/edited.md'] = str_replace('Second.', 'Third.', $updated['docs/edited.md']);
    $mirror = fakeIncrementalGitCheckout($source, [$first => $original, $second => $updated, $rewritten => $forcedHistory], [$second => $first], $head);
    $sync = app(SourceSyncService::class);
    config(['ai.embeddings.enabled' => true]);

    try {
        Queue::fake([EmbedItemSectionJob::class]);
        expect($sync->sync($source))->toMatchArray(['git_sync_mode' => 'full', 'files_read' => 6, 'items_upserted' => 5]);
        $items = Item::query()->where('source_id', $source->id)->get()->keyBy('path');
        expect($items['edited.md']->git_blob_sha)->toBe(sha1('blob '.strlen($original['docs/edited.md'])."\0".$original['docs/edited.md']));
        $links = ItemLink::query()->where('from_item_id', $items['links.md']->id)->get()->keyBy('target');
        $unrelated = ItemLink::query()->where('from_item_id', $items['untouched.md']->id)->sole();
        $revision = static fn (string $itemId): string => DB::table('vault_version_items')
            ->where('vault_version_id', VaultVersion::query()->where('organisation_id', $source->organisation_id)->orderByDesc('sequence')->whereNotNull('sequence')->firstOrFail()->id)
            ->where('item_id', $itemId)->value('item_revision_id');
        $untouchedRevision = $revision($items['untouched.md']->id);
        $priorLinkRevision = $revision($items['links.md']->id);
        $unchangedSection = $items['edited.md']->sections()->where('heading', 'Keep')->sole();

        Queue::fake([EmbedItemSectionJob::class]);
        $head = $second;
        expect($sync->sync($source))->toMatchArray(['git_sync_mode' => 'incremental', 'files_read' => 3, 'items_upserted' => 3, 'issues' => []]);
        expect($items['renamed.md']->fresh()->path)->toBe('moved.md')
            ->and($items['renamed.md']->fresh()->visibility->value)->toBe('public')
            ->and($source->fresh()->declaredTrustLevel())->toBe(TrustLevelEnum::Reference)
            ->and($items['deleted.md']->fresh())->toBeNull()
            ->and($links['renamed.md']->fresh()->to_item_id)->toBe($items['renamed.md']->id)
            ->and($links['deleted.md']->fresh()->to_item_id)->toBeNull()
            ->and($links['New Target']->fresh()->to_item_id)->toBe(Item::query()->where('source_id', $source->id)->where('path', 'new.md')->sole()->id)
            ->and($unrelated->fresh()->getAttributes())->toBe($unrelated->getAttributes())
            ->and($revision($items['untouched.md']->id))->toBe($untouchedRevision)
            ->and($revision($items['links.md']->id))->not->toBe($priorLinkRevision);
        Queue::assertNotPushed(EmbedItemSectionJob::class, fn (EmbedItemSectionJob $job): bool => $job->itemSectionId === $unchangedSection->id);
        Queue::assertPushed(EmbedItemSectionJob::class, 2);

        $head = $rewritten;
        expect($sync->sync($source))->toMatchArray(['git_sync_mode' => 'full', 'files_read' => 1, 'items_upserted' => 1])
            ->and($source->fresh()->last_synced_commit)->toBe($rewritten)
            ->and($links['New Target']->fresh()->to_item_id)->toBeNull()
            ->and($revision($items['untouched.md']->id))->toBe($untouchedRevision)
            ->and(Item::query()->where('source_id', $source->id)->count())->toBe(4);
    } finally {
        File::deleteDirectory($mirror);
    }
});

it('uses the source visibility for undeclared files and reclassifies existing items and history on edit', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $source = Source::factory()->create([
        'provider' => SourceProviderEnum::Git, 'remote_url' => 'https://example.test/brain.git', 'path' => null,
        'default_visibility' => VisibilityEnum::Public,
    ]);
    $head = str_repeat('a', 40);
    $mirror = fakeIncrementalGitCheckout($source, [$head => [
        'inherited.md' => "# Overview\n\nBluebell protocol.",
        'restricted.md' => "---\nvisibility: restricted\n---\n# Private draft",
        'public.md' => "---\nvisibility: public\n---\n# Public draft",
        'registry.json' => '{"name":"UI Kit","items":[{"name":"button","type":"registry:ui"}]}',
    ]], [], $head);
    $owner = grantInstanceSuperAdmin(User::factory()->create());
    $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $source->organisation, RoleEnum::Owner);
    $issued = app(CreateApiKeyAction::class)->execute(
        $principal, 'Public reader', ScopeTypeEnum::Organisation, $source->organisation_id, RoleEnum::Guest, VisibilityEnum::Public,
    );
    $headers = ['Authorization' => 'Bearer '.$issued['plain']];
    $searchUrl = '/api/v1/search?'.http_build_query(['scope' => $source->organisation_id, 'q' => 'bluebell', 'mode' => 'keyword']);
    $mcpSearch = fn (): TestResponse => $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'instituta_search', 'arguments' => ['q' => 'bluebell', 'mode' => 'keyword']],
    ], $headers + ['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0]]);
    $sourceForm = [
        'name' => $source->name, 'provider' => $source->provider->value, 'remote_url' => $source->remote_url,
        'ref' => $source->ref, 'adapter' => $source->adapter->value,
    ];

    try {
        expect(app(SourceSyncService::class)->sync($source))->toMatchArray(['items_upserted' => 5, 'visibility_capped_count' => 0]);
        $items = Item::query()->where('source_id', $source->id)->get()->keyBy('path');
        $inherited = $items['inherited.md'];
        $revision = ItemRevision::query()->where('item_id', $inherited->id)->sole();
        $itemUrl = '/api/v1/items/'.$inherited->id;
        $vaultLabel = VaultVersion::query()->where('organisation_id', $source->organisation_id)->whereNotNull('sequence')->sole()->label;

        expect($inherited->visibility)->toBe(VisibilityEnum::Public)
            ->and($inherited->getRawOriginal('declared_visibility'))->toBeNull()
            ->and($items['restricted.md']->visibility)->toBe(VisibilityEnum::Restricted)
            ->and($items['registry.json']->visibility)->toBe(VisibilityEnum::Public)
            ->and($items['registry/button']->visibility)->toBe(VisibilityEnum::Public);
        $this->getJson($searchUrl, $headers)->assertOk()->assertJsonPath('results.0.id', $inherited->id);
        $this->getJson($itemUrl.'?as_of='.$vaultLabel, $headers)->assertOk();
        $mcpSearch()->assertOk()->assertJsonPath('result.structuredContent.results.0.id', $inherited->id);

        $this->actingAs($owner)->put(route('repositories.update', $source), $sourceForm + ['default_visibility' => 'restricted'])
            ->assertRedirect()->assertSessionHasNoErrors();

        expect($inherited->refresh()->visibility)->toBe(VisibilityEnum::Restricted)
            ->and($revision->refresh()->getRawOriginal('visibility'))->toBe('restricted')
            ->and(Activity::query()->where('subject_id', $source->id)->where('event', 'source.disclosure_changed')->sole()->properties->get('items_reclassified'))->toBe(4);
        $this->getJson($searchUrl, $headers)->assertOk()->assertJsonPath('results', []);
        $this->getJson($itemUrl, $headers)->assertNotFound();
        $this->getJson($itemUrl.'?as_of='.$vaultLabel, $headers)->assertNotFound();
        $mcpSearch()->assertOk()->assertJsonPath('result.structuredContent.results', []);

        $report = app(SourceSyncService::class)->sync($source, isForced: false);
        expect($report)->toMatchArray(['git_sync_mode' => 'full', 'visibility_capped_count' => 1])
            ->and($report['issues'][0])->toMatchArray(['path' => 'public.md', 'code' => 'visibility_capped', 'severity' => 'warning'])
            ->and(Activity::query()->where('subject_id', $source->id)->where('event', 'source.synced')->where('properties->visibility_capped_count', 1)->exists())->toBeTrue();

        $this->actingAs($owner)->put(route('repositories.update', $source), $sourceForm + ['default_visibility' => 'public'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson($searchUrl, $headers)->assertOk()->assertJsonPath('results.0.id', $inherited->id);
        $this->getJson($itemUrl.'?as_of='.$vaultLabel, $headers)->assertNotFound();
        expect($items['restricted.md']->refresh()->visibility)->toBe(VisibilityEnum::Restricted);

        expect(app(SourceSyncService::class)->sync($source, isForced: false))->toMatchArray(['git_sync_mode' => 'full', 'visibility_capped_count' => 0]);
        $latestLabel = VaultVersion::query()->where('organisation_id', $source->organisation_id)
            ->whereNotNull('sequence')->orderByDesc('sequence')->firstOrFail()->label;
        $this->getJson($itemUrl.'?as_of='.$latestLabel, $headers)->assertOk();
        $this->getJson($itemUrl.'?as_of='.$vaultLabel, $headers)->assertNotFound();
    } finally {
        File::deleteDirectory($mirror);
    }
});

it('falls back to stored blob metadata when the ancestor tree cannot be listed', function (): void {
    $source = Source::factory()->create(['provider' => SourceProviderEnum::Git, 'remote_url' => 'https://example.test/brain.git', 'path' => null]);
    $first = str_repeat('a', 40);
    $second = str_repeat('b', 40);
    $head = $first;
    $mirror = fakeIncrementalGitCheckout($source, [
        $first => ['keep.md' => '# Keep', 'edit.md' => '# First'],
        $second => ['keep.md' => '# Keep', 'edit.md' => '# Second'],
    ], [$second => $first], $head, unavailableTrees: [$first]);
    $sync = app(SourceSyncService::class);

    try {
        expect($sync->sync($source))->toMatchArray(['commit' => $first, 'files_read' => 2]);
        $head = $second;
        expect($sync->sync($source))->toMatchArray(['git_sync_mode' => 'full', 'commit' => $second, 'files_read' => 1])
            ->and(Item::query()->where('source_id', $source->id)->orderBy('path')->pluck('title')->all())->toBe(['Second', 'Keep']);
    } finally {
        File::deleteDirectory($mirror);
    }
});

it('re-screens an unchanged Git commit when ingest inputs change', function (string $changedInput): void {
    $source = Source::factory()->create(['provider' => SourceProviderEnum::Git, 'remote_url' => 'https://example.test/brain.git', 'path' => null]);
    $head = str_repeat('a', 40);
    $mirror = fakeIncrementalGitCheckout($source, [$head => ['keep.md' => '# Keep']], [], $head);
    $fixture = storage_path('framework/testing/ingest-'.Str::uuid7().'.php');
    $fingerprints = new class extends IngestFingerprintService
    {
        public bool $hasSimulatedZip = true;

        public ?string $changedParser = null;

        protected function extensionVersion(string $extension): array
        {
            return $extension === 'zip'
                ? ($this->hasSimulatedZip ? [true, '1.22.0'] : [false, false])
                : parent::extensionVersion($extension);
        }

        protected function parserVersion(string $package): array
        {
            $version = parent::parserVersion($package);
            if ($package === $this->changedParser) {
                $version[1] = str_repeat('0', 40);
            }

            return $version;
        }
    };
    app()->instance(IngestFingerprintService::class, $fingerprints);
    $sync = app(SourceSyncService::class);

    try {
        if (str_ends_with($changedInput, '.php')) {
            File::ensureDirectoryExists(dirname($fixture));
            File::put($fixture, "<?php\n// Initial fingerprint input.\n");
            File::partialMock()->shouldReceive('allFiles')->with(app_path('Brain'))
                ->andReturn([new SplFileInfo($fixture, dirname($changedInput), $changedInput)]);
        }

        expect($sync->sync($source))->toMatchArray(['git_sync_mode' => 'full', 'files_read' => 1])
            ->and($sync->sync($source, isForced: false))->toMatchArray(['skipped_unchanged' => true, 'files_read' => 0]);
        $fingerprintBefore = $source->refresh()->last_sync_report['git_index_fingerprint'];

        if (str_ends_with($changedInput, '.php')) {
            File::put($fixture, "<?php\n// Revised fingerprint input.\n");
        } elseif ($changedInput === 'zip') {
            $fingerprints->hasSimulatedZip = false;
        } else {
            $fingerprints->changedParser = $changedInput;
        }

        expect($sync->sync($source, isForced: false))->toMatchArray(['git_sync_mode' => 'full', 'files_read' => 1, 'commit' => $head])
            ->and($source->refresh()->last_sync_report['git_index_fingerprint'])->not->toBe($fingerprintBefore);
    } finally {
        File::delete($fixture);
        File::deleteDirectory($mirror);
    }
})->with([
    'screening rules' => 'Scanners/SecretPiiScanner.php',
    'adapter' => 'Adapters/MarkdownAdapter.php',
    'parser' => 'Support/MarkdownStructureParser.php',
    'CommonMark' => 'league/commonmark',
    'YAML' => 'symfony/yaml',
    'PDF parser' => 'smalot/pdfparser',
    'ZIP extension availability' => 'zip',
]);

it('keeps the previous vault published when another source publishes and prunes the pinned base', function (): void {
    $source = Source::factory()->create(['provider' => SourceProviderEnum::Git, 'remote_url' => 'https://example.test/brain.git', 'path' => null]);
    $first = str_repeat('a', 40);
    $second = str_repeat('b', 40);
    $third = str_repeat('c', 40);
    $head = $first;
    $mirror = fakeIncrementalGitCheckout($source, [
        $first => ['keep.md' => '# Keep', 'edit.md' => "# Edit\n\nFirst."],
        $second => ['keep.md' => '# Keep', 'edit.md' => "# Edit\n\nSecond."],
        $third => ['keep.md' => '# Keep', 'edit.md' => "# Edit\n\nThird."],
    ], [$second => $first, $third => $second], $head);
    $sync = app(SourceSyncService::class);
    $latest = fn (): VaultVersion => VaultVersion::query()->where('organisation_id', $source->organisation_id)
        ->whereNotNull('sequence')->orderByDesc('sequence')->firstOrFail();
    $paths = fn (VaultVersion $vault): array => DB::table('vault_version_items as memberships')
        ->join('item_revisions as revisions', 'revisions.id', '=', 'memberships.item_revision_id')
        ->where('memberships.vault_version_id', $vault->id)->orderBy('revisions.path')->pluck('revisions.path')->all();

    try {
        expect($sync->sync($source))->toMatchArray(['commit' => $first, 'files_read' => 2]);
        $base = $latest();
        $base->forceFill(['created_at' => now()->subDays(200)])->save();
        $didPublish = false;
        $otherVault = null;
        DB::listen(function (QueryExecuted $query) use ($base, &$didPublish, &$otherVault): void {
            $sql = str_replace(['"', chr(96)], '', $query->sql);
            if ($didPublish || ! str_contains($sql, 'from vault_versions where organisation_id = ? and sequence is not null order by sequence desc')) {
                return;
            }

            $didPublish = true;
            $otherVault = VaultVersion::factory()->create([
                'organisation_id' => $base->organisation_id,
                'label' => 'instituta@v2',
                'sequence' => 2,
                'source_commits' => $base->source_commits,
            ]);
            foreach (DB::table('vault_version_items')->where('vault_version_id', $base->id)->get() as $membership) {
                DB::table('vault_version_items')->insert([
                    'vault_version_id' => $otherVault->id,
                    'item_id' => $membership->item_id,
                    'item_revision_id' => $membership->item_revision_id,
                ]);
            }

            app(PruneVaultHistoryAction::class)->execute(false);
        });

        $head = $second;
        expect($sync->sync($source))->toMatchArray(['reason' => 'sync_failed'])
            ->and($base->fresh()->pruned_at)->not->toBeNull()
            ->and($source->refresh()->sync_status)->toBe(SyncStatusEnum::Failed)
            ->and($source->last_synced_commit)->toBe($first)
            ->and($latest()->id)->toBe($otherVault->id)
            ->and($paths($latest()))->toBe(['edit.md', 'keep.md']);

        $head = $third;
        expect($sync->sync($source))->toMatchArray(['git_sync_mode' => 'full', 'commit' => $third, 'files_read' => 2])
            ->and($paths($latest()))->toBe(['edit.md', 'keep.md']);
    } finally {
        File::deleteDirectory($mirror);
    }
});

it('rejects publication when a carried membership is missing from the completed draft', function (): void {
    $source = Source::factory()->create(['provider' => SourceProviderEnum::Git, 'remote_url' => 'https://example.test/brain.git', 'path' => null]);
    $first = str_repeat('a', 40);
    $second = str_repeat('b', 40);
    $head = $first;
    $mirror = fakeIncrementalGitCheckout($source, [
        $first => ['keep.md' => '# Keep', 'edit.md' => '# First'],
        $second => ['keep.md' => '# Keep', 'edit.md' => '# Second'],
    ], [$second => $first], $head);
    $sync = app(SourceSyncService::class);

    try {
        expect($sync->sync($source))->toMatchArray(['commit' => $first, 'files_read' => 2]);
        $kept = Item::query()->where('source_id', $source->id)->where('path', 'keep.md')->sole();
        $didRemoveMembership = false;
        Event::listen(TransactionCommitted::class, function () use ($source, $kept, &$didRemoveMembership): void {
            if ($didRemoveMembership) {
                return;
            }

            $draftId = VaultVersion::query()->where('sync_source_id', $source->id)->value('id');
            $didRemoveMembership = $draftId !== null && DB::table('vault_version_items')
                ->where('vault_version_id', $draftId)->where('item_id', $kept->id)->delete() === 1;
        });

        $head = $second;
        expect($sync->sync($source))->toMatchArray(['reason' => 'sync_failed', 'message' => 'The draft vault is missing source items. Retry the source sync.'])
            ->and($didRemoveMembership)->toBeTrue()
            ->and($source->refresh()->last_synced_commit)->toBe($first)
            ->and(VaultVersion::query()->where('organisation_id', $source->organisation_id)->whereNotNull('sequence')->count())->toBe(1);
    } finally {
        File::deleteDirectory($mirror);
    }
});

it('reindexes all items from a modified registry and screens an asset when only its sidecar changes', function (): void {
    Storage::fake('local');
    $source = Source::factory()->create(['provider' => SourceProviderEnum::Git, 'remote_url' => 'https://example.test/brain.git', 'path' => 'docs']);
    $first = str_repeat('a', 40);
    $second = str_repeat('b', 40);
    $third = str_repeat('c', 40);
    $head = $first;
    $logo = '<svg xmlns="http://www.w3.org/2000/svg" width="2" height="2"></svg>';
    $original = [
        'docs/registry.json' => '{"items":[{"name":"keep"},{"name":"drop"}]}',
        'docs/logo.svg' => $logo,
        'docs/logo.svg.meta.yml' => 'title: Original',
        'docs/stable.md' => '# Stable',
    ];
    $updated = [
        'docs/registry.json' => '{"items":[{"name":"keep"}]}',
        'docs/logo.svg.meta.yml' => 'title: coordinator@fixture.localhost',
        'docs/credential.md' => "# Example configuration\n\nDB_PASSWORD=synthetic-local-password",
    ] + $original;
    $mirror = fakeIncrementalGitCheckout($source, [$first => $original, $second => $updated, $third => []], [$second => $first, $third => $second], $head);
    $sync = app(SourceSyncService::class);

    try {
        expect($sync->sync($source))->toMatchArray(['files_read' => 4, 'items_upserted' => 5]);
        $head = $second;
        $report = $sync->sync($source);
        expect($report)->toMatchArray(['git_sync_mode' => 'incremental', 'files_read' => 4, 'items_upserted' => 2])
            ->and(array_column($report['skipped'], 'reason'))->toContain('secret_pii:email_address', 'secret_pii:env_assignment')
            ->and(Item::query()->where('source_id', $source->id)->orderBy('path')->pluck('path')->all())->toBe(['registry.json', 'registry/keep', 'stable.md']);

        $consent = Str::uuid7()->toString();
        $source->forceFill(['personal_data_consent_id' => $consent])->save();
        expect($sync->sync($source, isForced: false))->toMatchArray(['git_sync_mode' => 'full', 'files_read' => 5, 'items_upserted' => 4])
            ->and(Item::query()->where('source_id', $source->id)->where('path', 'logo.svg')->sole()->personal_data_consent_id)->toBe($consent);

        $head = $third;
        expect($sync->sync($source))->toMatchArray(['git_sync_mode' => 'incremental', 'files_read' => 0, 'items_upserted' => 0, 'issues' => []])
            ->and(Item::query()->where('source_id', $source->id)->count())->toBe(0);
    } finally {
        File::deleteDirectory($mirror);
    }
});

it('re-screens unchanged Git blobs when the index settings or manifest change or a full sync is requested', function (): void {
    Queue::fake();
    $source = Source::factory()->create(['provider' => SourceProviderEnum::Git, 'remote_url' => 'https://example.test/brain.git', 'path' => null]);
    $first = str_repeat('a', 40);
    $second = str_repeat('b', 40);
    $head = $first;
    $original = [
        'instituta.json' => '{"default_visibility":"public","trust_level":"reference"}',
        'version.md' => '# Version',
    ];
    $updated = ['instituta.json' => '{"default_visibility":"internal","trust_level":"authoritative"}'] + $original;
    $mirror = fakeIncrementalGitCheckout($source, [$first => $original, $second => $updated], [$second => $first], $head);
    $sync = app(SourceSyncService::class);

    try {
        $report = $sync->sync($source);
        expect($report)->toMatchArray(['files_read' => 2, 'visibility_capped_count' => 1])
            ->and($report['issues'][0])->toMatchArray(['path' => 'version.md', 'code' => 'visibility_capped', 'severity' => 'warning'])
            ->and(Item::query()->where('source_id', $source->id)->sole()->visibility)->toBe(VisibilityEnum::Internal)
            ->and($sync->sync($source, isForced: false)['files_read'])->toBe(0);
        $source->forceFill(['maximum_trust_level' => TrustLevelEnum::Reference])->save();
        expect($sync->sync($source, isForced: false))->toMatchArray(['git_sync_mode' => 'full', 'files_read' => 2])
            ->and(Item::query()->where('source_id', $source->id)->sole()->trust_level)->toBe(TrustLevelEnum::Reference);

        $report = $source->refresh()->last_sync_report;
        $report['git_index_fingerprint'] = 'old-reader';
        $source->forceFill(['last_sync_report' => $report])->save();
        expect($sync->sync($source, isForced: false))->toMatchArray(['git_sync_mode' => 'full', 'files_read' => 2]);

        $head = $second;
        expect($sync->sync($source))->toMatchArray(['git_sync_mode' => 'full', 'files_read' => 2])
            ->and(Item::query()->where('source_id', $source->id)->sole()->visibility->value)->toBe('internal');

        $this->artisan('instituta:sync', ['source' => $source->id, '--full' => true])->assertSuccessful();
        expect($source->refresh()->last_sync_report)->toMatchArray(['git_sync_mode' => 'full', 'files_read' => 2]);

        $this->artisan('instituta:sync', ['source' => $source->id, '--full' => true, '--queue' => true])->assertSuccessful();
        Queue::assertPushed(SyncSourceJob::class, fn (SyncSourceJob $job): bool => $job->sourceId === $source->id && $job->uniqueId() === $source->id.':rebuild');
    } finally {
        File::deleteDirectory($mirror);
    }
});

it('updates links from unchanged notes when a Git sync adds or removes an alias', function (): void {
    $source = Source::factory()->create(['provider' => SourceProviderEnum::Git, 'remote_url' => 'https://example.test/brain.git', 'path' => null]);
    [$first, $second, $third] = [str_repeat('a', 40), str_repeat('b', 40), str_repeat('c', 40)];
    $head = $first;
    $plain = ['links.md' => "# Links\n\n[[Go-live plan]] and ![[Go-live plan#Risks]]", 'plan.md' => "# Launch plan\n\n## Risks\n\nNone."];
    $aliased = [...$plain, 'plan.md' => "---\naliases: [Go-live plan]\n---\n".$plain['plan.md']];
    $mirror = fakeIncrementalGitCheckout($source, [$first => $plain, $second => $aliased, $third => $plain], [$second => $first, $third => $second], $head);
    $targets = static fn (): array => ItemLink::query()->orderBy('relation')->pluck('to_item_id', 'relation')->all();

    try {
        app(SourceSyncService::class)->sync($source);
        $plan = Item::query()->where('path', 'plan.md')->sole()->id;
        expect($targets())->toBe(['embeds' => null, 'links_to' => null]);

        $head = $second;
        expect(app(SourceSyncService::class)->sync($source))->toMatchArray(['git_sync_mode' => 'incremental', 'files_read' => 1])
            ->and($targets())->toBe(['embeds' => $plan, 'links_to' => $plan]);

        $head = $third;
        app(SourceSyncService::class)->sync($source);
        expect($targets())->toBe(['embeds' => null, 'links_to' => null]);
    } finally {
        File::deleteDirectory($mirror);
    }
});
