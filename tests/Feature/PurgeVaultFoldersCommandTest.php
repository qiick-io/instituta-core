<?php

declare(strict_types=1);

use App\Enums\SourceProviderEnum;
use App\Models\Item;
use App\Models\ItemChange;
use App\Models\ItemRevision;
use App\Models\Organisation;
use App\Models\Source;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->workspace = storage_path('framework/testing/vault-folders-'.Str::uuid7());
    File::ensureDirectoryExists($this->workspace);
    foreach (['kept', 'plugin', 'deleted'] as $name) {
        File::put($this->workspace.'/'.$name.'.md', "# {$name}\n\nSynthetic {$name}marker text.\n");
    }

    $this->source = app(SourceRegistryService::class)->add(
        organisation: Organisation::factory()->create(),
        name: 'Synthetic vault',
        provider: SourceProviderEnum::Local,
        localPath: $this->workspace,
    );
    app(SourceSyncService::class)->sync($this->source->fresh());

    // Recreate what a sync stored before the reader skipped these folders.
    foreach (['plugin.md' => 'team/.obsidian/plugins/x/README.md', 'deleted.md' => '.Trash/deleted.md'] as $from => $to) {
        foreach (['items', 'item_revisions', 'item_changes'] as $table) {
            DB::table($table)->where('path', $from)->update(['path' => $to]);
        }
    }
});

afterEach(fn () => File::deleteDirectory($this->workspace));

it('lists vault folder items and removes nothing without confirmation', function (): void {
    $this->artisan('instituta:purge-vault-folders')
        ->expectsOutputToContain('team/.obsidian/plugins/x/README.md')
        ->expectsConfirmation('Remove these 2 paths and their history? Files in the repositories stay as they are.', 'no')
        ->expectsOutputToContain('Nothing was removed.')
        ->assertSuccessful();

    expect(Item::query()->count())->toBe(3)->and(ItemRevision::query()->count())->toBe(3);
});

it('removes confirmed items with their search rows and history and keeps the rest', function (): void {
    $this->artisan('instituta:purge-vault-folders')
        ->expectsConfirmation('Remove these 2 paths and their history? Files in the repositories stay as they are.', 'yes')
        ->assertSuccessful();

    expect(Item::query()->pluck('path')->all())->toBe(['kept.md'])
        ->and(ItemRevision::query()->pluck('path')->all())->toBe(['kept.md'])
        ->and(ItemChange::query()->pluck('path')->all())->toBe(['kept.md'])
        ->and(DB::table('vault_version_items')->count())->toBe(1);

    if (DB::getDriverName() === 'sqlite') {
        expect(DB::table('item_sections_fts')->distinct()->pluck('item_id')->all())->toBe(Item::query()->pluck('id')->all());
    }

    $this->artisan('instituta:purge-vault-folders')->expectsOutputToContain('No indexed item')->assertSuccessful();
    expect(app(SourceSyncService::class)->sync($this->source->fresh())['items_upserted'])->toBe(3);
});

it('removes history that a later sync left behind', function (): void {
    Item::query()->where('path', '!=', 'kept.md')->delete();

    $this->artisan('instituta:purge-vault-folders', ['--force' => true])->assertSuccessful();

    expect(ItemRevision::query()->pluck('path')->all())->toBe(['kept.md']);
});

it('leaves a source alone while its sync runs', function (): void {
    $lock = app(SourceSyncService::class)->lockFor($this->source->id);
    $lock->get();

    try {
        $this->artisan('instituta:purge-vault-folders', ['--force' => true])
            ->expectsOutputToContain('Synthetic vault')
            ->assertFailed();
    } finally {
        $lock->release();
    }

    expect(Item::query()->count())->toBe(3);
});

it('ignores paths that people chose in the in-app store', function (): void {
    Source::query()->whereKey($this->source->id)->update(['provider' => SourceProviderEnum::Native]);

    $this->artisan('instituta:purge-vault-folders')->expectsOutputToContain('No indexed item')->assertSuccessful();
});
