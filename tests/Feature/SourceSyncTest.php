<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\RemoveSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Brain\Exceptions\DenylistHitException;
use App\Enums\SourceAdapterEnum;
use App\Enums\SourceProviderEnum;
use App\Enums\SyncStatusEnum;
use App\Jobs\SyncSourceJob;
use App\Models\Company;
use App\Models\GitCredential;
use App\Models\Item;
use App\Models\ItemAlias;
use App\Models\ItemChange;
use App\Models\ItemLink;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Source;
use App\Models\SourceVersion;
use App\Models\StructuredRow;
use App\Models\StructuredTable;
use App\Models\User;
use App\Models\VaultVersion;
use App\Services\ContextFreezeService;
use App\Services\GitSourceSyncService;
use App\Services\SectionHtmlRendererService;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncBudgetService;
use App\Services\SourceSyncService;
use App\Services\SourceWritePressureService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Dotenv\Dotenv;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Symfony\Component\Process\Process as SymfonyProcess;

beforeEach(function (): void {
    setIngestDenylist(['acme', 'globex', 'initech']);
});

it('refuses to add a source that hits the denylist', function (): void {
    $organisation = Organisation::factory()->create();

    expect(fn () => app(SourceRegistryService::class)->add(
        organisation: $organisation,
        name: 'Acme Globex Docs',
        provider: SourceProviderEnum::Local,
        localPath: base_path('tests/Unit/Brain/Fixtures/native'),
    ))->toThrow(DenylistHitException::class);

    expect(Source::query()->count())->toBe(0);
});

it('allows sources when the denylist is empty', function (): void {
    setIngestDenylist([]);
    $organisation = Organisation::factory()->create();

    $source = app(SourceRegistryService::class)->add(
        organisation: $organisation,
        name: 'Acme Globex Docs',
        provider: SourceProviderEnum::Local,
        localPath: base_path('tests/Unit/Brain/Fixtures/native'),
    );

    expect($source->id)->not->toBeNull()
        ->and(Source::query()->count())->toBe(1);
});

it('syncs a local source and indexes fixture items', function (): void {
    $organisation = Organisation::factory()->create();
    $fixture = base_path('tests/Unit/Brain/Fixtures/native');

    $source = app(SourceRegistryService::class)->add(
        organisation: $organisation,
        name: 'Native fixture',
        provider: SourceProviderEnum::Local,
        localPath: $fixture,
        ref: null,
        path: null,
        isShared: true,
    );

    $connection = DB::connection();
    $connection->enableQueryLog();
    try {
        $report = app(SourceSyncService::class)->sync($source->fresh());
        $queries = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    expect(array_filter($queries, fn (array $entry): bool => preg_match('/^select .* from ["`]?item_sections["`]?\s+where .*["`]?anchor["`]?\s*=/i', $entry['query']) === 1))
        ->toBeEmpty();

    $source->refresh();

    expect($source->sync_status)->toBe(SyncStatusEnum::Ok)
        ->and($report['items_upserted'])->toBeGreaterThan(0)
        ->and(Item::query()->where('source_id', $source->id)->count())->toBeGreaterThan(0)
        ->and(Item::query()->where('source_id', $source->id)->where('path', 'rules/coding.md')->exists())->toBeTrue()
        ->and(SourceVersion::query()->where('source_id', $source->id)->where('label', 'HEAD')->exists())->toBeTrue()
        ->and(VaultVersion::query()->where('organisation_id', $organisation->id)->count())->toBe(1)
        ->and($source->last_sync_report)->toHaveKeys(['items_upserted', 'skipped', 'issues', 'commit']);
})->group('connector-runtime-local');

it('indexes the text around managed rule exports and versions the whole file', function (): void {
    $workspace = storage_path('framework/testing/sync-rule-export-'.Str::uuid7());
    File::ensureDirectoryExists($workspace);
    config(['instituta.ingest.local_source_roots' => [dirname($workspace)]]);

    $block = "<!-- instituta-rules:begin digest=sample snapshot=none destination=public areas=support -->\r\n"
        ."## Exported guidance\r\n\r\nHandle a [[private-escalation]] by hand.\r\n<!-- instituta-rules:end -->\r\n";
    $before = "---\ntitle: Support handbook\n---\n\n## Before\n\nOpen the request.\n\n";
    $after = "\n## After\n\nRecord the outcome.\n";
    File::put($workspace.'/AGENTS.md', $before.$block.$after);
    File::put($workspace.'/CLAUDE.md', $block);

    try {
        $source = app(SourceRegistryService::class)->add(
            organisation: Organisation::factory()->create(),
            name: 'Support handbook',
            provider: SourceProviderEnum::Local,
            localPath: $workspace,
        );
        $sync = app(SourceSyncService::class);
        $sync->sync($source->fresh());

        $item = Item::query()->where('source_id', $source->id)->sole();
        $hash = hash('sha256', "AGENTS.md\n".$before.$block.$after);
        expect($item->path)->toBe('AGENTS.md')
            ->and($item->content_hash)->toBe($hash)
            ->and($item->sections()->orderBy('position')->pluck('markdown')->all())->toBe([
                "## Before\n\nOpen the request.",
                "## After\n\nRecord the outcome.",
            ])
            ->and(ItemLink::query()->where('from_item_id', $item->id)->exists())->toBeFalse();

        $withUnmatchedBegin = str_replace('## Before', "<!-- instituta-rules:begin -->\n\n## Before", $before);
        $updated = $withUnmatchedBegin.str_replace('by hand', 'with a checklist', $block).$after;
        File::put($workspace.'/AGENTS.md', $updated);
        $sync->sync($source->fresh());

        expect($item->fresh()->content_hash)->toBe(hash('sha256', "AGENTS.md\n".$updated))
            ->and($item->sections()->where('heading', 'Before')->sole()->markdown)->toContain('Open the request.')
            ->and($item->sections()->where('heading', 'After')->sole()->markdown)->toContain('Record the outcome.')
            ->and($item->sections()->where('heading', 'Exported guidance')->exists())->toBeFalse();
    } finally {
        File::deleteDirectory($workspace);
    }
});

it('reports unregistered product selectors without changing item memberships', function (): void {
    $workspace = storage_path('framework/testing/sync-product-selectors-'.Str::uuid7());
    File::ensureDirectoryExists($workspace);

    try {
        $organisation = Organisation::factory()->create();
        $company = Company::factory()->own()->create(['organisation_id' => $organisation->id]);
        $product = Product::factory()->create(['company_id' => $company->id, 'slug' => 'paper-sail']);
        $foreign = Product::factory()->create();
        $declarations = [
            'slug' => $product->slug,
            'uuid' => $product->id,
            'fleet' => 'fleet',
            'typo' => 'paper-sails',
            'foreign' => $foreign->id,
        ];
        foreach ($declarations as $name => $selector) {
            File::put($workspace.'/'.$name.'.md', "---\nproduct: {$selector}\n---\n\n## Sail check\n\nCheck the paper sail.\n");
        }

        $source = app(SourceRegistryService::class)->add($organisation, 'Sail checks', SourceProviderEnum::Local, localPath: $workspace);
        $report = app(SourceSyncService::class)->sync($source);
        $issues = collect($report['issues'])->where('code', 'unregistered_product');

        expect($source->refresh()->sync_status)->toBe(SyncStatusEnum::Ok)
            ->and($report['items_upserted'])->toBe(count($declarations))
            ->and($source->last_sync_report['issues'])->toEqual($report['issues'])
            ->and($issues->pluck('path')->all())->toEqualCanonicalizing(['foreign.md', 'typo.md'])
            ->and($issues->pluck('severity')->all())->toBe(['warning', 'warning'])
            ->and(Item::query()->where('source_id', $source->id)->whereNotNull('product_id')->exists())->toBeFalse();
    } finally {
        File::deleteDirectory($workspace);
    }
});

it('indexes ten nested and sibling headings with bounded identifiers and working section links', function (): void {
    $workspace = storage_path('framework/testing/sync-long-fields-'.Str::uuid7());
    $folder = str_repeat('nested-directory/', 16);
    $path = $folder.'guide.md';
    $stableKey = str_repeat('guide-key-', 30);
    $title = str_repeat('Édition ', 40).' Reference';
    $platform = str_repeat('platform-', 7).'details';
    $addendum = str_repeat('addendum-', 7).'details';
    $architecture = str_repeat('architecture-', 5).'details';
    $heading = str_repeat('implementation-detail-', 4);
    $longHeading = str_repeat('review-checklist-', 18).'complete';
    $headings = [
        '# Root', '## Guide', '### '.$platform, '#### '.$addendum, '##### '.$architecture,
        '###### '.$heading.'first', '###### '.$heading.'second',
        '##### Operations', '###### Deployment', '###### '.$longHeading,
    ];
    $parentAnchor = 'root/guide/'.$platform.'/'.$addendum.'/'.$architecture;
    $fullAnchor = $parentAnchor.'/'.$heading.'second';
    $target = $path.'#'.$fullAnchor;
    File::ensureDirectoryExists($workspace.'/'.$folder);

    try {
        File::put($workspace.'/'.$path, "---\ntitle: $title\nstable_key: $stableKey\n---\n".implode("\n\n", $headings));
        File::put($workspace.'/links.md', "---\nsuperseded_by: $stableKey\n---\n# Links\n\n[Read the section]($target)\n\n[Another section]($path#root/guide)\n\n[[$stableKey#$fullAnchor|Wiki section]]");
        $source = app(SourceRegistryService::class)->add(Organisation::factory()->create(), 'Long fields', SourceProviderEnum::Local, localPath: $workspace);
        $sync = app(SourceSyncService::class);

        $report = $sync->sync($source);

        expect($report)->toMatchArray(['items_upserted' => 2, 'sections_upserted' => 11, 'links_upserted' => 3, 'issues' => []]);
        $guide = Item::query()->where('source_id', $source->id)->where('path', '!=', 'links.md')->sole();
        $sections = $guide->sections()->orderBy('position')->get();
        $anchors = $sections->pluck('anchor')->all();

        expect($guide->path)->toEndWith('.md')
            ->and($guide->title)->toStartWith('Édition ')
            ->and($sections)->toHaveCount(10)
            ->and(array_unique($anchors))->toBe($anchors)
            ->and($anchors[4])->toBe($parentAnchor)
            ->and($anchors[5])->not->toBe($anchors[6])
            ->and($anchors[6])->toStartWith($parentAnchor.'/')
            ->and($sections[9]->markdown)->toContain($longHeading);

        expect(Item::query()->where('source_id', $source->id)->where('path', 'links.md')->sole()->superseded_by)->toBe($guide->stable_key);
        expect(Item::query()->where('source_id', $source->id)->matchingReference($path)->sole()->id)->toBe($guide->id)
            ->and(Item::query()->where('source_id', $source->id)->matchingReference($stableKey)->sole()->id)->toBe($guide->id);

        $links = ItemLink::query()->where('to_item_id', $guide->id)->orderBy('target')->get();
        expect($links)->toHaveCount(3)->and($links->pluck('target')->unique())->toHaveCount(3);

        foreach ([$guide->path, $guide->stable_key, $guide->title, ...$sections->pluck('heading'), ...$anchors, ...$links->pluck('target')] as $value) {
            expect(mb_strlen($value))->toBeLessThanOrEqual(255);
        }

        $html = app(SectionHtmlRendererService::class)->render(
            "[Read the section]($target), [Jump](#$fullAnchor) and [[$stableKey#$fullAnchor|Wiki section]]",
            $links->mapWithKeys(fn (ItemLink $link): array => [$link->target => '/explorer/guide'])->all(),
        );
        expect($html)->toContain(
            'href="/explorer/guide#'.$anchors[6].'">Read the section</a>',
            'href="#'.$anchors[6].'">Jump</a>',
            'href="/explorer/guide#'.$anchors[6].'">Wiki section</a>',
        );

        expect($sync->sync($source))->toMatchArray(['items_upserted' => 2, 'issues' => []]);
        expect($guide->refresh()->sections()->orderBy('position')->pluck('anchor')->all())->toBe($anchors)
            ->and(ItemRevision::query()->where('item_id', $guide->id)->count())->toBe(1);
    } finally {
        File::deleteDirectory($workspace);
    }
});

it('enforces statement and transaction SQL budgets before dispatching queries', function (): void {
    $connection = DB::connection();
    $executed = 0;
    DB::listen(function ($query) use (&$executed): void {
        if ($query->sql === 'select ? as budget_probe') {
            $executed++;
        }
    });

    $tooLarge = str_repeat('x', SourceSyncBudgetService::STATEMENT_BYTES);
    expect(fn () => SourceSyncBudgetService::run(fn () => $connection->select('select ? as budget_probe', [$tooLarge])))
        ->toThrow(RuntimeException::class, 'The sync statement exceeds its 2 MiB SQL payload limit.');
    expect($executed)->toBe(0);

    $payload = str_repeat('x', SourceSyncBudgetService::STATEMENT_BYTES - 1024);
    expect(fn () => $connection->transaction(fn () => SourceSyncBudgetService::run(function () use ($connection, $payload): void {
        for ($position = 0; $position < 9; $position++) {
            $connection->select('select ? as budget_probe', [$payload]);
        }
    })))->toThrow(RuntimeException::class, 'The sync transaction exceeds its SQL payload or statement count limit.');
    expect($executed)->toBe(8);

    $connection->select('select ? as budget_probe', [$tooLarge]);
    expect($executed)->toBe(9);
});

it('reports a failing item, rolls back its move and links and retries it on the same commit', function (): void {
    $workspace = storage_path('framework/testing/sync-item-failure-'.Str::uuid7());
    File::ensureDirectoryExists($workspace.'/.git');
    Process::fake(["'git' 'rev-parse' 'HEAD'" => Process::result(output: str_repeat('a', 40)."\n")]);

    try {
        File::put($workspace.'/original.md', "---\nstable_key: guide\n---\n# Original\n\n[Keep](remaining.md)");
        File::put($workspace.'/new.md', "---\nstable_key: swap\n---\n# Swap");
        File::put($workspace.'/remaining.md', '# Remaining');
        $source = app(SourceRegistryService::class)->add(Organisation::factory()->create(), 'Item failure', SourceProviderEnum::Local, localPath: $workspace);
        $sync = app(SourceSyncService::class);
        expect($sync->sync($source))->toMatchArray(['items_upserted' => 3, 'issues' => []]);
        $guide = Item::query()->where('source_id', $source->id)->where('stable_key', 'guide')->sole();
        $swap = Item::query()->where('source_id', $source->id)->where('stable_key', 'swap')->sole();

        File::put($workspace.'/first.md', '# First');
        File::put($workspace.'/new.md', "---\nstable_key: guide\n---\n# New\n\n[Reject](broken-target.md)");
        File::put($workspace.'/original.md', "---\nstable_key: swap\n---\n# Swap");
        File::put($workspace.'/remaining.md', '# Updated');
        $shouldReject = true;
        $connection = DB::connection();
        $connection->beforeExecuting(static function (string $sql, array $bindings) use ($connection, &$shouldReject): void {
            if ($shouldReject && preg_match('/^insert into ["`]item_links["`]/', $sql) === 1
                && in_array('broken-target.md', $bindings, true)) {
                throw new QueryException($connection->getName(), $sql, $bindings, new PDOException('Fixture link rejected.', 23000));
            }
        });

        try {
            $report = $sync->sync($source);

            expect($report)->toMatchArray(['items_upserted' => 2, 'sections_upserted' => 2, 'links_upserted' => 0])
                ->and($report['issues'])->toHaveCount(2)
                ->and($report['issues'][0])->toMatchArray(['path' => 'new.md', 'code' => 'item_index_failed'])
                ->and($report['issues'][0]['message'])->toContain('23000')->not->toContain('broken-target.md')
                ->and($report['issues'][1])->toMatchArray(['path' => 'original.md', 'code' => 'item_index_failed']);
            expect($source->refresh()->last_sync_report)->toEqual($report)
                ->and($source->sync_status)->toBe(SyncStatusEnum::Ok)
                ->and($guide->refresh()->path)->toBe('original.md')
                ->and($guide->sections()->sole()->heading)->toBe('Original')
                ->and($guide->outboundLinks()->sole()->target)->toBe('remaining.md')
                ->and($swap->refresh()->path)->toBe('new.md')
                ->and(ItemAlias::query()->where('item_id', $guide->id)->exists())->toBeFalse()
                ->and(ItemChange::query()->where('item_id', $guide->id)->count())->toBe(1)
                ->and(ItemRevision::query()->where('item_id', $guide->id)->count())->toBe(1)
                ->and(Item::query()->where('source_id', $source->id)->pluck('title')->all())->toContain('First', 'Updated');
        } finally {
            $shouldReject = false;
        }

        expect($sync->sync($source, isForced: false))->toMatchArray(['items_upserted' => 4, 'links_upserted' => 1, 'issues' => []])
            ->and($guide->refresh()->path)->toBe('new.md')
            ->and($swap->refresh()->path)->toBe('original.md')
            ->and($guide->sections()->sole()->heading)->toBe('New')
            ->and(ItemAlias::query()->where('item_id', $guide->id)->sole()->path)->toBe('original.md');
    } finally {
        File::deleteDirectory($workspace);
    }
});

it('keeps earlier chunks and safely finishes the same commit once the database connection recovers', function (): void {
    $workspace = storage_path('framework/testing/sync-disconnect-'.Str::uuid7());
    File::ensureDirectoryExists($workspace.'/.git');
    $commit = str_repeat('a', 40);
    Process::fake(fn () => Process::result(output: $commit."\n"));
    Sleep::fake();

    try {
        for ($position = 1; $position <= 30; $position++) {
            $name = sprintf('note-%02d', $position);
            File::put($workspace.'/'.$name.'.md', $position === 1 ? "# First note\n\n[Last note](note-30.md)" : '# '.$name);
        }

        $source = app(SourceRegistryService::class)->add(Organisation::factory()->create(), 'Chunked sync fixture', SourceProviderEnum::Local, localPath: $workspace);
        $isDisconnected = true;
        $failedAttempts = 0;
        ItemSection::creating(function (ItemSection $section) use (&$isDisconnected, &$failedAttempts): void {
            if ($isDisconnected && $section->heading === 'note-27') {
                $failedAttempts++;
                throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
            }
        });

        $sync = app(SourceSyncService::class);
        $report = $sync->sync($source);

        expect($report)->toMatchArray([
            'reason' => 'database_connection_lost',
            'is_retryable' => true,
            'phase' => 'item indexing',
            'chunk' => DB::getDriverName() === 'mysql' ? 6 : 2,
            'items_upserted' => 25,
            'sections_upserted' => 25,
        ])->and($report['message'])->toContain('Retry the sync')->not->toContain('SQLSTATE')
            ->and($failedAttempts)->toBe(3);
        expect($source->refresh()->sync_status)->toBe(SyncStatusEnum::Failed)
            ->and($source->last_synced_commit)->toBeNull()
            ->and($source->last_sync_report)->toEqual($report);
        $firstId = Item::query()->where('source_id', $source->id)->where('path', 'note-01.md')->sole()->id;
        expect(Item::query()->where('source_id', $source->id)->count())->toBe(25)
            ->and(VaultVersion::query()->whereNotNull('sequence')->exists())->toBeFalse();
        $draft = VaultVersion::query()->where('sync_source_id', $source->id)->sole();
        $principal = Principal::factory()->create(['organisation_id' => $source->organisation_id]);
        expect(fn () => app(ContextFreezeService::class)->freeze($draft, $principal, 'Interrupted sync'))
            ->toThrow(InvalidArgumentException::class, 'This vault snapshot is still being published.');
        createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $source->organisation_id, 'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Restricted]);
        $key = app(CreateApiKeyAction::class)->execute(
            principal: $principal,
            name: 'First import reader',
            scopeType: ScopeTypeEnum::Organisation,
            scopeId: $source->organisation_id,
            role: RoleEnum::Owner,
            maxVisibility: VisibilityEnum::Restricted,
        );
        $headers = ['Authorization' => 'Bearer '.$key['plain']];
        $this->getJson('/api/v1/items?scope='.$source->organisation_id, $headers)->assertOk()->assertJsonPath('items', []);
        $this->getJson('/api/v1/items/'.$firstId, $headers)->assertNotFound();

        $isDisconnected = false;
        $retry = $sync->sync($source, isForced: false);

        expect($retry)->toMatchArray(['items_upserted' => 30, 'sections_upserted' => 30, 'links_upserted' => 1, 'issues' => [], 'commit' => $commit]);
        $published = VaultVersion::query()->where('organisation_id', $source->organisation_id)->sole();
        expect($published->source_commits)->toBe([$source->id => $commit])
            ->and(DB::table('vault_version_items')->where('vault_version_id', $published->id)->count())->toBe(30)
            ->and(ItemChange::query()->where('source_id', $source->id)->count())->toBe(30);
        $link = ItemLink::query()->where('from_item_id', $firstId)->sole();
        expect($link->toItem?->path)->toBe('note-30.md');
    } finally {
        File::deleteDirectory($workspace);
    }
});

it('recognizes a committed chunk after losing its acknowledgement', function (): void {
    $workspace = storage_path('framework/testing/sync-commit-acknowledgement-'.Str::uuid7());
    File::ensureDirectoryExists($workspace);
    Sleep::fake();

    try {
        File::put($workspace.'/note.md', '# Acknowledgement fixture');
        $source = app(SourceRegistryService::class)->add(Organisation::factory()->create(), 'Commit acknowledgement fixture', SourceProviderEnum::Local, localPath: $workspace);
        $hasLostAcknowledgement = false;
        Event::listen(TransactionCommitted::class, function () use ($source, &$hasLostAcknowledgement): void {
            if (! $hasLostAcknowledgement && Item::query()->where('source_id', $source->id)->exists()) {
                $hasLostAcknowledgement = true;
                throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
            }
        });

        $report = app(SourceSyncService::class)->sync($source);

        expect($hasLostAcknowledgement)->toBeTrue()
            ->and($report)->toMatchArray(['items_upserted' => 1, 'sections_upserted' => 1, 'issues' => []]);
        expect(ItemChange::query()->where('source_id', $source->id)->sole()->kind->value)->toBe('created');
        expect($source->refresh()->sync_status)->toBe(SyncStatusEnum::Ok);
    } finally {
        File::deleteDirectory($workspace);
    }
});

it('carries forward a different source published while a vault draft is being copied', function (): void {
    $organisation = Organisation::factory()->create();
    $registry = app(SourceRegistryService::class);
    $workspace = base_path('tests/Unit/Brain/Fixtures/native');
    $first = $registry->add($organisation, 'First source', SourceProviderEnum::Local, localPath: $workspace);
    $second = $registry->add($organisation, 'Second source', SourceProviderEnum::Local, localPath: $workspace);
    $third = $registry->add($organisation, 'Third source', SourceProviderEnum::Local, localPath: $workspace);
    $sync = app(SourceSyncService::class);
    $sync->sync($first);
    $firstItemIds = Item::query()->where('source_id', $first->id)->pluck('id');
    $hasInterleaved = false;

    Event::listen(TransactionCommitted::class, function () use ($second, $third, $firstItemIds, &$hasInterleaved): void {
        if ($hasInterleaved) {
            return;
        }

        $draft = VaultVersion::query()->where('sync_source_id', $second->id)->first();
        if ($draft !== null && DB::table('vault_version_items')->where('vault_version_id', $draft->id)->whereIn('item_id', $firstItemIds)->exists()) {
            $hasInterleaved = true;
            app(SourceSyncService::class)->sync($third);
        }
    });

    $report = $sync->sync($second);

    expect($hasInterleaved)->toBeTrue()
        ->and($report['issues'])->toBe([]);
    $latest = VaultVersion::query()->where('organisation_id', $organisation->id)->where('sequence', 3)->sole();
    expect(array_keys($latest->source_commits))->toEqualCanonicalizing([$first->id, $second->id, $third->id]);
    expect(DB::table('vault_version_items')->where('vault_version_id', $latest->id)->count())
        ->toBe(Item::query()->where('organisation_id', $organisation->id)->count());
});

it('reports an oversized document while retaining its prior revision and syncing other files', function (): void {
    $workspace = storage_path('framework/testing/sync-large-document-'.Str::uuid7());
    File::ensureDirectoryExists($workspace);

    try {
        File::put($workspace.'/guide.md', '# Published guide');
        $source = app(SourceRegistryService::class)->add(Organisation::factory()->create(), 'Oversized document fixture', SourceProviderEnum::Local, localPath: $workspace);
        $sync = app(SourceSyncService::class);
        $sync->sync($source);

        File::put($workspace.'/guide.md', "# Oversized guide\n\n".str_repeat("## Procedure\n\nRead the procedure.\n\n", 501));
        File::put($workspace.'/reference.md', '# New reference');

        $report = $sync->sync($source);

        expect($report)->toMatchArray(['items_upserted' => 1, 'sections_upserted' => 1])
            ->and($report['issues'][0])->toMatchArray(['path' => 'guide.md', 'code' => 'item_index_failed'])
            ->and($report['issues'][0]['message'])->toContain('indexing size limit');
        expect(Item::query()->where('source_id', $source->id)->where('path', 'guide.md')->sole()->title)->toBe('Published guide');
        expect(Item::query()->where('source_id', $source->id)->where('path', 'reference.md')->exists())->toBeTrue();
    } finally {
        File::deleteDirectory($workspace);
    }
});

it('refuses a local directory that changes between workspace selection and reading', function (): void {
    $workspace = storage_path('framework/testing/local-read-change-'.uniqid());
    $sourceDirectory = $workspace.'/brain';
    File::copyDirectory(base_path('tests/Unit/Brain/Fixtures/native'), $sourceDirectory);
    File::ensureDirectoryExists($sourceDirectory.'/.git');
    File::ensureDirectoryExists($workspace.'/replacement');
    $organisation = Organisation::factory()->create();
    $source = app(SourceRegistryService::class)->add($organisation, 'Local workspace', SourceProviderEnum::Local, localPath: $sourceDirectory);
    $previousStoragePath = storage_path();
    // Other parallel tests sync their own sources while this test checks temporary file cleanup.
    app()->useStoragePath($workspace.'/isolated-storage');
    $snapshotParent = storage_path('app/instituta/snapshots');
    $snapshotsBefore = File::isDirectory($snapshotParent) ? File::directories($snapshotParent) : [];

    try {
        Process::fake(function () use ($workspace, $sourceDirectory) {
            rename($sourceDirectory, $workspace.'/previous');
            rename($workspace.'/replacement', $sourceDirectory);

            return Process::result(output: "fixture\n");
        });

        $report = app(SourceSyncService::class)->sync($source);

        expect($report)->toMatchArray([
            'reason' => 'sync_failed',
            'message' => 'Local source changed while it was being read.',
            'items_upserted' => 0,
        ]);
        expect(Item::query()->where('source_id', $source->id)->exists())->toBeFalse();
        expect(File::isDirectory($snapshotParent) ? File::directories($snapshotParent) : [])->toBe($snapshotsBefore);
    } finally {
        app()->useStoragePath($previousStoragePath);
        File::deleteDirectory($workspace);
    }
});

it('logs and skips hard-linked files when syncing a local source', function (): void {
    $workspace = storage_path('framework/testing/local-hard-links-'.uniqid());
    $sourceDirectory = $workspace.'/brain';
    File::copyDirectory(base_path('tests/Unit/Brain/Fixtures/native'), $sourceDirectory);

    try {
        File::copy($sourceDirectory.'/rules/coding.md', $workspace.'/fixture.md');
        expect(link($workspace.'/fixture.md', $sourceDirectory.'/rules/linked.md'))->toBeTrue();
        $organisation = Organisation::factory()->create();
        $source = app(SourceRegistryService::class)->add($organisation, 'Local workspace', SourceProviderEnum::Local, localPath: $sourceDirectory);
        Log::spy();

        app(SourceSyncService::class)->sync($source);

        expect($source->refresh()->sync_status)->toBe(SyncStatusEnum::Ok)
            ->and(Item::query()->where('source_id', $source->id)->where('path', 'rules/coding.md')->exists())->toBeTrue()
            ->and(Item::query()->where('source_id', $source->id)->where('path', 'rules/linked.md')->exists())->toBeFalse();
        Log::shouldHaveReceived('warning')->with('Skipped a hard-linked file in an indexed local source.')->once();
    } finally {
        File::deleteDirectory($workspace);
    }
});

it('reuses unchanged private copies and screens them while publishing local edits, renames and deletions', function (): void {
    $workspace = storage_path('framework/testing/local-snapshot-'.Str::uuid7());
    $directory = $workspace.'/brain';
    File::ensureDirectoryExists($directory);
    File::put($directory.'/keep.md', '# Keep');
    File::put($directory.'/edited.md', '# First');
    File::put($directory.'/before.md', '# Renamed');
    File::put($directory.'/removed.md', '# Removed');
    File::put($directory.'/contact.md', "# Contact\n\nContact coordinator@fixture.localhost.");
    $source = app(SourceRegistryService::class)->add(Organisation::factory()->create(), 'Local snapshot fixture', SourceProviderEnum::Local, localPath: $directory);
    $previousStoragePath = storage_path();
    app()->useStoragePath($workspace.'/private');
    $cache = storage_path('app/instituta/local-sources/'.$source->id);
    $tree = $cache.'/current/tree';

    try {
        $sync = app(SourceSyncService::class);
        expect($sync->sync($source)['files_read'])->toBe(5);
        $unchangedInode = fileinode($tree.'/keep.md');
        $editedInode = fileinode($tree.'/edited.md');
        $mtime = filemtime($directory.'/edited.md');
        expect($unchangedInode)->not->toBeFalse()->not->toBe(fileinode($directory.'/keep.md'));

        File::put($directory.'/edited.md', '# Other');
        touch($directory.'/edited.md', $mtime);
        rename($directory.'/before.md', $directory.'/after.md');
        unlink($directory.'/removed.md');
        $report = $sync->sync($source);

        clearstatcache(true);
        expect(fileinode($tree.'/keep.md'))->toBe($unchangedInode)
            ->and(fileinode($tree.'/edited.md'))->not->toBe($editedInode)
            ->and(File::exists($tree.'/before.md'))->toBeFalse()
            ->and(File::exists($tree.'/removed.md'))->toBeFalse();
        expect($report['files_read'])->toBe(4)
            ->and($report['skipped'])->toContain(['path' => 'contact.md', 'reason' => 'secret_pii:email_address']);
        expect(Item::query()->where('source_id', $source->id)->pluck('title', 'path')->all())->toEqual([
            'keep.md' => 'Keep',
            'edited.md' => 'Other',
            'after.md' => 'Renamed',
        ]);

        unlink($directory.'/keep.md');
        symlink($directory.'/edited.md', $directory.'/keep.md');
        expect($sync->sync($source)['reason'])->toBe('sync_failed');
        expect(File::get($tree.'/keep.md'))->toBe('# Keep');

        app(RemoveSourceAction::class)->execute($source);
        expect(is_dir($cache))->toBeFalse();
    } finally {
        app()->useStoragePath($previousStoragePath);
        File::deleteDirectory($workspace);
    }
});

it('copies a fresh local tree when rebuilding the index', function (string $trigger): void {
    $workspace = storage_path('framework/testing/local-rebuild-'.Str::uuid7());
    $directory = $workspace.'/brain';
    File::ensureDirectoryExists($directory);
    File::put($directory.'/guide.md', '# Guide');
    $source = app(SourceRegistryService::class)->add(Organisation::factory()->create(), 'Local rebuild fixture', SourceProviderEnum::Local, localPath: $directory);
    $previousStoragePath = storage_path();
    app()->useStoragePath($workspace.'/private');
    $copy = storage_path('app/instituta/local-sources/'.$source->id.'/current/tree/guide.md');

    try {
        $sync = app(SourceSyncService::class);
        expect($sync->sync($source)['files_read'])->toBe(1);
        $inode = fileinode($copy);
        expect($inode)->not->toBeFalse();

        if ($trigger === 'ingest fingerprint') {
            $source->refresh();
            $source->forceFill(['last_sync_report' => [
                ...$source->last_sync_report,
                'local_index_fingerprint' => 'previous-reader',
            ]])->save();
            $sync->sync($source, isForced: false);
        } elseif ($trigger === 'operator command') {
            $this->artisan('instituta:sync', ['source' => $source->id, '--full' => true])->assertSuccessful();
        } else {
            $sync->sync($source, shouldRebuild: true);
        }

        clearstatcache(true);
        expect(fileinode($copy))->not->toBeFalse()->not->toBe($inode);
        expect($source->refresh()->sync_status)->toBe(SyncStatusEnum::Ok)
            ->and(Item::query()->where('source_id', $source->id)->sole()->title)->toBe('Guide');
    } finally {
        app()->useStoragePath($previousStoragePath);
        File::deleteDirectory($workspace);
    }
})->with(['requested rebuild', 'ingest fingerprint', 'operator command']);

it('allows only registered HTTPS Git repo addresses', function (string $remote): void {
    $organisation = Organisation::factory()->create();

    expect(fn () => app(SourceRegistryService::class)->add($organisation, 'External repository', SourceProviderEnum::Git, remoteUrl: $remote))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'git@example.test:brain.git', 'localhost:/brain.git', 'file:///brain.git',
    'ssh://git@github.com/brain.git', 'git://github.com/brain.git', 'http://github.com/brain.git',
    'https://github.com:444/brain.git', 'https://other.example.test/brain.git', 'https://github.com.example.test/brain.git',
    'https://user:secret@github.com/brain.git', 'https://github.com/brain.git?query=yes',
]);

it('indexes a Git mirror with sanitised config, proxy and credential variables and LFS smudge disabled for every child', function (): void {
    $organisation = Organisation::factory()->create();
    config(['instituta.ingest.git_allowed_hosts' => 'example.test:8443']);
    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('example.test')->once()->andReturn(['8.8.8.8']);
    $this->app->instance(HostResolverContract::class, $resolver);
    $this->app->forgetInstance(RemoteUrlGuard::class);

    $source = app(SourceRegistryService::class)->add(
        organisation: $organisation,
        name: 'Git fixture',
        provider: SourceProviderEnum::Git,
        remoteUrl: 'https://example.test:8443/qiick/brain.git',
        ref: 'main',
    );

    $mirror = storage_path('app/instituta/sources/'.$source->id);
    File::ensureDirectoryExists($mirror);
    File::copyDirectory(base_path('tests/Unit/Brain/Fixtures/native'), $mirror);
    File::ensureDirectoryExists($mirror.'/.git');

    // Symfony quotes argv on macOS/Linux ("'git' 'fetch' …"), so avoid literal 'git fetch *' patterns.
    Process::fake(function (PendingProcess $process) use ($mirror) {
        $command = is_array($process->command)
            ? implode(' ', $process->command)
            : (string) $process->command;

        if (str_contains($command, 'help --config')) {
            return Process::result(output: "http.curloptResolve\n");
        }

        if (str_contains($command, 'remote.origin.url')) {
            return Process::result(output: "https://example.test:8443/qiick/brain.git\n");
        }

        if (str_contains($command, 'ls-remote')) {
            return Process::result(output: "abcdef0123456789abcdef0123456789abcdef01\trefs/heads/main\nabcdef0123456789abcdef0123456789abcdef01\trefs/tags/v1.0.0\n");
        }

        if (str_contains($command, 'rev-parse')) {
            return Process::result(output: "abcdef0123456789abcdef0123456789abcdef01\n");
        }

        if (str_contains($command, 'ls-tree')) {
            $tree = '';
            foreach (File::allFiles($mirror) as $file) {
                $contents = $file->getContents();
                $tree .= sprintf("100644 blob %s %d\t%s\0", sha1($contents), strlen($contents), $file->getRelativePathname());
            }

            return Process::result(output: $tree);
        }

        return Process::result();
    });

    $inheritedEnvironment = [
        'GIT_CONFIG_COUNT' => '1',
        'GIT_ASKPASS' => '/fixture/askpass',
        'SSH_ASKPASS' => '/fixture/askpass',
        'SSH_ASKPASS_REQUIRE' => 'force',
        'SSH_AUTH_SOCK' => '/fixture/agent.sock',
        'SUDO_ASKPASS' => '/fixture/askpass',
        'GCM_PROVIDER' => 'github',
        'GH_TOKEN' => 'fixture-only',
        'NETRC' => '/fixture/netrc',
        'INSTITUTA_GIT_ASKPASS_PASSWORD' => 'fixture-only',
        'INSTITUTA_GIT_AUTH_HEADER' => 'fixture-only',
        'INSTITUTA_GITHUB_TOKEN' => 'fixture-only',
        'HTTPS_PROXY' => 'https://proxy.example.test',
    ];
    $previousEnvironment = [];

    foreach ($inheritedEnvironment as $name => $value) {
        $previousEnvironment[$name] = getenv($name);
        putenv($name.'='.$value);
    }

    try {
        $report = app(SourceSyncService::class)->sync($source->fresh());
    } finally {
        foreach ($previousEnvironment as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }

        File::deleteDirectory($mirror);
    }

    $source->refresh();

    Process::assertRan(function (PendingProcess $process): bool {
        $command = $process->command;
        $haystack = is_array($command) ? implode(' ', $command) : (string) $command;

        return str_contains($haystack, 'fetch --quiet')
            && str_contains($haystack, '--no-tags --filter=blob:none')
            && str_contains($haystack, 'origin +refs/heads/main:refs/remotes/origin/main')
            && str_contains($haystack, 'http.curloptResolve=example.test:8443:8.8.8.8')
            && str_contains($haystack, 'http.followRedirects=false')
            && str_contains($haystack, 'http.proxy=')
            && $process->environment['GIT_ALLOW_PROTOCOL'] === 'https'
            && $process->timeout === 120;
    });

    Process::assertDidntRun(function (PendingProcess $process) use ($inheritedEnvironment): bool {
        foreach (array_keys($inheritedEnvironment) as $name) {
            if (($process->environment[$name] ?? null) !== false) {
                return true;
            }
        }

        return ($process->environment['GIT_LFS_SKIP_SMUDGE'] ?? null) !== '1';
    });

    expect($source->sync_status)->toBe(SyncStatusEnum::Ok)
        ->and($source->last_synced_commit)->toBe('abcdef0123456789abcdef0123456789abcdef01')
        ->and($report['items_upserted'])->toBeGreaterThan(0)
        ->and(Item::query()->where('source_id', $source->id)->count())->toBeGreaterThan(0)
        ->and(SourceVersion::query()->where('source_id', $source->id)->where('label', 'v1.0.0')->exists())->toBeTrue()
        ->and(VaultVersion::query()->where('organisation_id', $organisation->id)->exists())->toBeTrue();
})->group('connector-runtime-git');

it('gives Docker Git syncs time to finish before the database queue retries them', function (): void {
    $entrypoint = File::get(base_path('docker/entrypoint.sh'));
    $dockerEnvironment = Dotenv::parse(File::get(base_path('.env.docker.example')));
    expect(preg_match('/\bqueue:work\b[^\r\n]* --timeout=(\d+)\b/', $entrypoint, $matches))->toBe(1);

    $workerTimeout = (int) $matches[1];
    expect($workerTimeout)->toBeGreaterThan(config('instituta.ingest.git_timeout_seconds'))
        ->and(config('queue.connections.database.retry_after'))->toBeGreaterThan($workerTimeout)
        ->and((int) $dockerEnvironment['DB_QUEUE_RETRY_AFTER'])->toBeGreaterThan($workerTimeout);
});

it('refuses all Git transport when DNS has a non-public or empty answer', function (array $addresses): void {
    $source = Source::factory()->create(['provider' => SourceProviderEnum::Git, 'remote_url' => 'https://github.com/qiick/brain.git']);
    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('github.com')->once()->andReturn($addresses);
    $this->app->instance(HostResolverContract::class, $resolver);
    $this->app->forgetInstance(RemoteUrlGuard::class);
    Process::fake();

    $report = app(SourceSyncService::class)->sync($source);

    expect($source->refresh()->sync_status)->toBe(SyncStatusEnum::Failed)
        ->and($report['message'])->toContain('Git source destination refused');
    Process::assertNothingRan();
})->with([
    'mixed public and private' => [['8.8.8.8', '10.0.0.5']],
    'loopback' => [['127.0.0.1']],
    'metadata' => [['169.254.169.254']],
    'cloud metadata outside link-local' => [['100.100.100.200']],
    'IPv6 link-local' => [['fe80::1']],
    'IPv4-mapped loopback' => [['::ffff:127.0.0.1']],
    'no answer' => [[]],
]);

it('pins the first GitHub resolution, then refuses a changed private answer on the next sync', function (): void {
    config(['instituta.ingest.git_max_mib' => 1]);
    $credential = GitCredential::factory()->create(['secret' => 'github-test-secret']);
    $source = Source::factory()->create([
        'organisation_id' => $credential->organisation_id,
        'provider' => SourceProviderEnum::Github,
        'remote_url' => 'https://github.com/qiick/brain.git',
        'connection_id' => $credential->id,
    ]);
    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('github.com')->twice()->andReturn(['2606:4700:4700::1111'], ['127.0.0.1']);
    $this->app->instance(HostResolverContract::class, $resolver);
    $this->app->forgetInstance(RemoteUrlGuard::class);
    Process::fake(function (PendingProcess $process) {
        if (in_array('help', (array) $process->command, true)) {
            return Process::result(output: "http.curloptResolve\n");
        }

        return Process::result(errorOutput: 'github-test-secret', exitCode: 1);
    });

    $sync = app(SourceSyncService::class);
    expect($sync->sync($source)['message'])->not->toContain('github-test-secret');
    expect($sync->sync($source)['message'])->toContain('Git source destination refused');

    Process::assertRanTimes(function (PendingProcess $process): bool {
        $arguments = (array) $process->command;

        return in_array('ls-remote', $arguments, true)
            && in_array('http.curloptResolve=github.com:443:[2606:4700:4700::1111]', $arguments, true)
            && in_array('2048', $arguments, true)
            && ! str_contains(implode(' ', $arguments), 'github-test-secret')
            && $process->environment['INSTITUTA_GIT_AUTH_HEADER'] === 'Authorization: Basic '.base64_encode('x-access-token:github-test-secret');
    }, 1);
});

it('rejects a checkout whose expanded assets exceed the Git mirror budget', function (): void {
    config(['instituta.ingest.git_max_mib' => 1]);
    $source = Source::factory()->create(['provider' => SourceProviderEnum::Git, 'remote_url' => 'https://github.com/qiick/brain.git']);
    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->once()->andReturn(['8.8.8.8']);
    $this->app->instance(HostResolverContract::class, $resolver);
    $this->app->forgetInstance(RemoteUrlGuard::class);
    $mirror = storage_path('app/instituta/sources/'.$source->id);
    File::ensureDirectoryExists($mirror.'/.git');
    Process::fake(fn (PendingProcess $process) => Process::result(output: match (true) {
        in_array('help', (array) $process->command, true) => "http.curloptResolve\n",
        in_array('remote.origin.url', (array) $process->command, true) => "https://github.com:443/qiick/brain.git\n",
        in_array('rev-parse', (array) $process->command, true) => str_repeat('a', 40)."\n",
        in_array('ls-tree', (array) $process->command, true) => '100644 blob '.str_repeat('b', 40)." 1048577\toversized.png\0",
        default => '',
    }));

    expect(app(SourceSyncService::class)->sync($source)['message'])->toContain('checkout exceeds')
        ->and(is_dir($mirror))->toBeFalse();
    Process::assertDidntRun(fn (PendingProcess $process): bool => in_array('checkout', (array) $process->command, true));
});

it('syncs a public GitHub repository without credentials and reports remote failures', function (?string $remoteError, ?array $expectedFailure, bool $isProtocolV0 = false): void {
    $workspace = storage_path('framework/testing/github-sync-'.Str::uuid7());
    $remote = $workspace.'/brain.git';
    $checkout = $workspace.'/checkout';
    File::copyDirectory(base_path('tests/Unit/Brain/Fixtures/native'), $checkout);
    File::put($checkout.'/history-only.txt', 'A historical blob outside the checkout.');

    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('github.com')->times($isProtocolV0 ? 2 : 1)->andReturn(['8.8.8.8']);
    $this->app->instance(HostResolverContract::class, $resolver);
    $this->app->forgetInstance(RemoteUrlGuard::class);
    $source = Source::factory()->github()->create([
        'remote_url' => 'https://github.com/example/brain.git',
        'ref' => 'main',
        'path' => null,
    ]);
    $mirror = storage_path('app/instituta/sources/'.$source->id);

    try {
        $environment = app(GitSourceSyncService::class)->environment();
        $environment['GIT_ALLOW_PROTOCOL'] = 'file';
        foreach ([
            ['git', 'init', '--initial-branch=main'],
            ['git', 'add', '.'],
            ['git', '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.test', 'commit', '-m', 'Initial content'],
            ['git', '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.test', 'tag', '-a', 'history-label', '-m', 'Historical tag'],
            ['git', 'tag', 'main'],
            ['git', 'rm', 'history-only.txt'],
            ['git', '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.test', 'commit', '-m', 'Current content'],
            ['git', 'clone', '--bare', '--', $checkout, $remote],
            ['git', '-C', $remote, 'config', 'uploadpack.allowFilter', 'true'],
        ] as $command) {
            (new SymfonyProcess($command, $checkout, $environment))->mustRun();
        }

        Process::fake(function (PendingProcess $process) use ($remote, $remoteError, $isProtocolV0) {
            $command = (array) $process->command;
            if (in_array('help', $command, true)) {
                return Process::result(output: "http.curloptResolve\n");
            }

            $environment = $process->environment;
            $isRemoteListing = in_array('ls-remote', $command, true);
            if ($isRemoteListing || in_array('fetch', $command, true)) {
                expect($command)->toContain('http.curloptResolve=github.com:443:8.8.8.8', 'http.sslVerify=true', 'http.followRedirects=false')
                    ->and(implode(' ', $command))->not->toContain('extraHeader')
                    ->and($environment['GIT_ASKPASS'] ?? false)->toBeFalse()
                    ->and($environment['INSTITUTA_GIT_AUTH_HEADER'] ?? false)->toBeFalse()
                    ->and($environment['GIT_ALLOW_PROTOCOL'])->toBe('https')
                    ->and($environment['GIT_TERMINAL_PROMPT'])->toBe('0')
                    ->and($environment['GIT_LFS_SKIP_SMUDGE'])->toBe('1')
                    ->and($process->timeout)->toBeLessThanOrEqual(120)
                    ->and($process->quietly)->toBeFalse();

                if ($remoteError !== null) {
                    return Process::result(errorOutput: $remoteError, exitCode: 128);
                }

                // Substitute the HTTPS endpoint at the process boundary so Git can read the bare fixture offline.
                if ($isRemoteListing) {
                    $remoteArgument = array_search('https://github.com:443/example/brain.git', $command, true);
                    expect($remoteArgument)->not->toBeFalse();
                    $command[$remoteArgument] = 'file://'.$remote;
                } else {
                    $command[array_search('origin', $command, true)] = 'file://'.$remote;
                }
                $environment['GIT_ALLOW_PROTOCOL'] = 'file';
                if ($isProtocolV0) {
                    array_splice($command, array_search('git', $command, true) + 1, 0, ['-c', 'protocol.version=0']);
                }
            }

            $localGit = new SymfonyProcess($command, $process->path, $environment, timeout: $process->timeout);
            $localGit->setInput($process->input);
            $localGit->run();

            return Process::result(output: $localGit->getOutput(), errorOutput: $localGit->getErrorOutput(), exitCode: $localGit->getExitCode());
        });

        $report = app(SourceSyncService::class)->sync($source);
        $source->refresh();

        Process::assertRanTimes(fn (PendingProcess $process): bool => in_array('ls-remote', (array) $process->command, true)
            && $process->environment['GIT_CEILING_DIRECTORIES'] === storage_path('app/instituta'), 1);

        if ($expectedFailure === null) {
            expect($report['message'] ?? null)->toBeNull();
            expect($source->sync_status)->toBe(SyncStatusEnum::Ok)
                ->and(Item::query()->where('source_id', $source->id)->where('path', 'rules/coding.md')->exists())->toBeTrue();
            Process::assertRan(fn (PendingProcess $process): bool => in_array('--stdin', (array) $process->command, true)
                && in_array('--filter=blob:none', (array) $process->command, true)
                && is_string($process->input) && trim($process->input) !== '');
            Process::assertRan(fn (PendingProcess $process): bool => in_array('checkout', (array) $process->command, true)
                && $process->environment['GIT_ALLOW_PROTOCOL'] === '');
            $environment['GIT_ALLOW_PROTOCOL'] = '';
            $parent = (new SymfonyProcess(['git', 'rev-parse', 'HEAD^'], $mirror, $environment))->mustRun();
            $historicalBlobs = app(GitSourceSyncService::class)->ancestorBlobs($mirror, trim($parent->getOutput()), $source->last_synced_commit);
            expect($historicalBlobs)->toHaveKey('history-only.txt');
            $historicalBlob = new SymfonyProcess(['git', 'cat-file', '-e', $historicalBlobs['history-only.txt']], $mirror, $environment);
            $historicalBlob->run();
            expect($historicalBlob->isSuccessful())->toBe($isProtocolV0)
                ->and($source->versions()->where('label', 'history-label')->exists())->toBeTrue();

            if ($isProtocolV0) {
                expect(app(SourceSyncService::class)->sync($source, isForced: false)['skipped_unchanged'] ?? false)->toBeTrue();
                Process::assertRanTimes(fn (PendingProcess $process): bool => in_array('--stdin', (array) $process->command, true), 1);
                Process::assertRanTimes(fn (PendingProcess $process): bool => in_array('--refetch', (array) $process->command, true)
                    && in_array('--no-filter', (array) $process->command, true), 1);
                Process::assertRanTimes(fn (PendingProcess $process): bool => in_array('--no-filter', (array) $process->command, true)
                    && ! in_array('--refetch', (array) $process->command, true), 1);
            } else {
                Process::assertDidntRun(fn (PendingProcess $process): bool => in_array('--refetch', (array) $process->command, true));
            }
        } else {
            expect($source->sync_status)->toBe(SyncStatusEnum::Failed)
                ->and($source->last_sync_report)->toEqual($report)
                ->and($report)->toMatchArray([...$expectedFailure, 'items_upserted' => 0])
                ->and(Item::query()->where('source_id', $source->id)->exists())->toBeFalse()
                ->and(is_dir($mirror))->toBeFalse();
        }
    } finally {
        File::deleteDirectory($mirror);
        File::deleteDirectory($workspace);
    }
})->with([
    'anonymous access' => [null, null],
    'legacy server rejects direct blob requests' => [null, null, true],
    'private repository' => [
        "fatal: could not read Username for 'https://github.com:443': terminal prompts disabled",
        ['reason' => 'auth_required', 'message' => 'This repository is private or GitHub refused anonymous access: choose a Git credential.'],
    ],
    'rate limit' => [
        'fatal: The requested URL returned error: 429',
        ['reason' => 'auth_required', 'message' => 'This repository is private or GitHub refused anonymous access: choose a Git credential.'],
    ],
    'server error' => [
        'fatal: The requested URL returned error: 503',
        ['reason' => 'sync_failed', 'message' => 'Git source operation failed. Check the repository, ref, Git credentials and size limit.'],
    ],
])->group('connector-runtime-github');

it('settles an interrupted queued sync only when the failed attempt owned the source lock', function (): void {
    $source = Source::factory()->syncing()->create();
    $queueId = (string) Str::uuid7();
    $lock = Cache::lock('instituta.source-sync:'.$source->id, 60, $queueId.':1');
    expect($lock->get())->toBeTrue();

    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('uuid')->andReturn($queueId);
    $queueJob->shouldReceive('attempts')->andReturn(2, 1);
    $job = (new SyncSourceJob($source->id))->setJob($queueJob);
    $exception = new RuntimeException('Worker stopped');

    $job->failed($exception);
    expect($source->refresh()->sync_status)->toBe(SyncStatusEnum::Syncing);

    $job->failed($exception);
    expect($source->refresh()->sync_status)->toBe(SyncStatusEnum::Failed)
        ->and($source->last_sync_report)->toMatchArray(['reason' => 'sync_failed', 'items_upserted' => 0]);

    expect(Cache::lock('instituta.source-sync:'.$source->id)->get())->toBeFalse();
});

it('keeps the previous vault published when an import yields between committed chunks', function (): void {
    $source = app(SourceRegistryService::class)->add(
        Organisation::factory()->create(), 'Pressure fixture', SourceProviderEnum::Local,
        localPath: base_path('tests/Unit/Brain/Fixtures/native'),
    );
    $sync = app(SourceSyncService::class);
    $sync->sync($source);
    $previous = VaultVersion::query()->where('organisation_id', $source->organisation_id)->whereNotNull('sequence')->sole();
    $jobId = Str::uuid7()->toString();
    $this->mock(SourceWritePressureService::class)->shouldReceive('isUnderPressure')->andReturn(false, true);

    $report = $sync->sync($source, jobId: $jobId, shouldRebuild: true);

    expect($report)->toMatchArray(['reason' => 'database_busy'])
        ->and($report['items_upserted'])->toBeGreaterThan(0)
        ->and($source->refresh()->sync_status)->toBe(SyncStatusEnum::Restarting)
        ->and($source->last_sync_report['reason'])->toBe('database_busy')
        ->and(VaultVersion::query()->where('organisation_id', $source->organisation_id)->whereNotNull('sequence')->sole()->id)->toBe($previous->id);

    $this->instance(SourceWritePressureService::class, new SourceWritePressureService);
    $sync->sync($source, jobId: $jobId, shouldRebuild: true);

    expect($source->refresh()->sync_status)->toBe(SyncStatusEnum::Ok)
        ->and(VaultVersion::query()->where('sync_job_id', $jobId)->whereNotNull('sequence')->exists())->toBeTrue();
});

it('persists structured tables and rows from a shadcn registry source', function (): void {
    $organisation = Organisation::factory()->create();
    $fixture = base_path('tests/Unit/Brain/Fixtures/shadcn-registry');

    $source = app(SourceRegistryService::class)->add(
        organisation: $organisation,
        name: 'Registry fixture',
        provider: SourceProviderEnum::Local,
        localPath: $fixture,
        adapter: SourceAdapterEnum::ShadcnRegistry,
        isShared: true,
    );

    app(SourceSyncService::class)->sync($source->fresh());

    $registryItem = Item::query()
        ->where('source_id', $source->id)
        ->where('path', 'registry.json')
        ->firstOrFail();

    $table = StructuredTable::query()
        ->where('item_id', $registryItem->id)
        ->where('table_key', 'registry')
        ->firstOrFail();

    expect(StructuredRow::query()->where('structured_table_id', $table->id)->count())->toBeGreaterThan(0);

    app(SourceSyncService::class)->sync($source->fresh());

    expect(StructuredTable::query()->where('item_id', $registryItem->id)->count())->toBe(1)
        ->and(StructuredRow::query()->where('item_id', $registryItem->id)->count())->toBeGreaterThan(0);
});

it('adds a source and syncs via artisan commands', function (): void {
    Queue::fake([SyncSourceJob::class]);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $organisation = Organisation::factory()->create();
    $fixture = base_path('tests/Unit/Brain/Fixtures/native');

    $options = [
        'name' => 'CLI local',
        '--organisation' => $organisation->id,
        '--provider' => 'local',
        '--local-path' => $fixture,
    ];
    $this->artisan('instituta:source:add', $options)->assertFailed();
    $superAdmin = grantInstanceSuperAdmin(User::factory()->create());
    $principal = app(GrantOrganisationAccessAction::class)->execute($superAdmin, $organisation, RoleEnum::Owner);
    $credential = app(CreateApiKeyAction::class)->execute($principal, 'Local import', ScopeTypeEnum::Organisation, $organisation->id,
        RoleEnum::Owner, VisibilityEnum::Restricted);

    putenv('INSTITUTA_API_KEY='.$credential['plain']);
    try {
        $this->artisan('instituta:source:add', [...$options, '--shared' => true])
            ->expectsOutputToContain('Change source sharing or visibility from Sources settings')
            ->assertFailed();
        $this->artisan('instituta:source:add', $options)->assertSuccessful();
    } finally {
        putenv('INSTITUTA_API_KEY');
    }

    $source = Source::query()->where('name', 'CLI local')->firstOrFail();
    Queue::assertPushed(SyncSourceJob::class, fn (SyncSourceJob $job): bool => $job->sourceId === $source->id && $job->afterCommit === true);

    $this->artisan('instituta:sync', [
        'source' => $source->id,
    ])->assertSuccessful();

    expect(Item::query()->where('source_id', $source->id)->count())->toBeGreaterThan(0);
});

it('queues SyncSourceJob when --queue is passed', function (): void {
    Queue::fake();

    $source = Source::factory()->create([
        'provider' => SourceProviderEnum::Local,
        'local_path' => base_path('tests/Unit/Brain/Fixtures/native'),
    ]);

    $this->artisan('instituta:sync', [
        'source' => $source->id,
        '--queue' => true,
    ])->assertSuccessful();

    Queue::assertPushed(SyncSourceJob::class, fn (SyncSourceJob $job): bool => $job->sourceId === $source->id);
});

it('prunes deleted paths on re-sync including sections links tables and search rows', function (): void {
    $root = storage_path('framework/testing/instituta-prune-delete-'.uniqid('', true));
    File::ensureDirectoryExists($root.'/notes');
    File::put($root.'/instituta.json', json_encode([
        'format' => 'instituta',
        'format_version' => 1,
        'name' => 'Prune delete fixture',
        'default_visibility' => 'internal',
        'areas' => ['notes'],
    ], JSON_THROW_ON_ERROR));
    File::put($root.'/notes/keep.md', <<<'MD'
---
title: Keep me
type: note
area: notes
visibility: internal
---

# Keep me

See [[drop]].
MD);
    File::put($root.'/notes/drop.md', <<<'MD'
---
title: Drop me
type: note
area: notes
visibility: internal
---

# Drop me

Body that should leave the index.
MD);

    $organisation = Organisation::factory()->create();
    $source = app(SourceRegistryService::class)->add(
        organisation: $organisation,
        name: 'Prune delete source',
        provider: SourceProviderEnum::Local,
        localPath: $root,
        isShared: true,
    );

    $otherOrganisation = Organisation::factory()->create();
    $otherSource = app(SourceRegistryService::class)->add(
        organisation: $otherOrganisation,
        name: 'Other org source',
        provider: SourceProviderEnum::Local,
        localPath: base_path('tests/Unit/Brain/Fixtures/native'),
        isShared: true,
    );
    app(SourceSyncService::class)->sync($otherSource->fresh());
    $otherItemCount = Item::query()->where('source_id', $otherSource->id)->count();

    app(SourceSyncService::class)->sync($source->fresh());

    $keep = Item::query()->where('source_id', $source->id)->where('path', 'notes/keep.md')->firstOrFail();
    $drop = Item::query()->where('source_id', $source->id)->where('path', 'notes/drop.md')->firstOrFail();
    $dropSectionIds = ItemSection::query()->where('item_id', $drop->id)->pluck('id')->all();

    expect($dropSectionIds)->not->toBeEmpty()
        ->and(ItemLink::query()->where('from_item_id', $keep->id)->where('to_item_id', $drop->id)->exists())->toBeTrue();

    $table = StructuredTable::query()->create([
        'item_id' => $drop->id,
        'organisation_id' => $organisation->id,
        'company_id' => $source->company_id,
        'product_id' => $source->product_id,
        'table_key' => 'tokens',
        'columns' => ['name'],
        'position' => 0,
    ]);
    StructuredRow::query()->create([
        'structured_table_id' => $table->id,
        'item_id' => $drop->id,
        'organisation_id' => $organisation->id,
        'company_id' => $source->company_id,
        'product_id' => $source->product_id,
        'values' => ['name' => 'teal'],
        'position' => 0,
    ]);

    File::delete($root.'/notes/drop.md');

    app(SourceSyncService::class)->sync($source->fresh());

    expect(Item::query()->where('source_id', $source->id)->where('path', 'notes/drop.md')->exists())->toBeFalse()
        ->and(Item::query()->where('source_id', $source->id)->where('path', 'notes/keep.md')->exists())->toBeTrue()
        ->and(ItemSection::query()->where('item_id', $drop->id)->count())->toBe(0)
        ->and(ItemLink::query()->where(function ($query) use ($drop): void {
            $query->where('from_item_id', $drop->id)->orWhere('to_item_id', $drop->id);
        })->count())->toBe(0)
        ->and(StructuredTable::query()->where('item_id', $drop->id)->count())->toBe(0)
        ->and(StructuredRow::query()->where('item_id', $drop->id)->count())->toBe(0)
        ->and(Item::query()->where('source_id', $otherSource->id)->count())->toBe($otherItemCount);

    if (Schema::hasTable('item_sections_fts')) {
        expect(DB::table('item_sections_fts')->whereIn('section_id', $dropSectionIds)->count())->toBe(0);
    }

    File::deleteDirectory($root);
});

it('prunes paths newly skipped by hygiene on re-sync', function (): void {
    $root = storage_path('framework/testing/instituta-prune-skip-'.uniqid('', true));
    File::ensureDirectoryExists($root.'/notes');
    File::put($root.'/instituta.json', json_encode([
        'format' => 'instituta',
        'format_version' => 1,
        'name' => 'Prune skip fixture',
        'default_visibility' => 'internal',
        'areas' => ['notes'],
    ], JSON_THROW_ON_ERROR));
    File::put($root.'/notes/keep.md', <<<'MD'
---
title: Keep me
type: note
area: notes
visibility: internal
---

# Keep me

Stays indexed.
MD);
    File::put($root.'/notes/soon-skipped.md', <<<'MD'
---
title: Soon skipped
type: note
area: notes
visibility: internal
---

# Soon skipped

Will move under .claude.
MD);

    $organisation = Organisation::factory()->create();
    $source = app(SourceRegistryService::class)->add(
        organisation: $organisation,
        name: 'Prune skip source',
        provider: SourceProviderEnum::Local,
        localPath: $root,
        isShared: true,
    );

    app(SourceSyncService::class)->sync($source->fresh());

    $skippedItem = Item::query()
        ->where('source_id', $source->id)
        ->where('path', 'notes/soon-skipped.md')
        ->firstOrFail();
    $skippedSectionIds = ItemSection::query()->where('item_id', $skippedItem->id)->pluck('id')->all();

    File::ensureDirectoryExists($root.'/.claude');
    File::move($root.'/notes/soon-skipped.md', $root.'/.claude/soon-skipped.md');

    $report = app(SourceSyncService::class)->sync($source->fresh());

    expect(Item::query()->where('id', $skippedItem->id)->exists())->toBeFalse()
        ->and(Item::query()->where('source_id', $source->id)->where('path', 'notes/keep.md')->exists())->toBeTrue()
        ->and(ItemSection::query()->where('item_id', $skippedItem->id)->count())->toBe(0)
        ->and(collect($report['skipped'])->pluck('path')->all())->toContain('.claude/soon-skipped.md');

    if (Schema::hasTable('item_sections_fts')) {
        expect(DB::table('item_sections_fts')->whereIn('section_id', $skippedSectionIds)->count())->toBe(0);
    }

    File::deleteDirectory($root);
});
