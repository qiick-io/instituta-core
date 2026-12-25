<?php

declare(strict_types=1);

use App\Brain\Scanners\SecretPiiScanner;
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
    $this->workspace = storage_path('framework/testing/skipped-folders-'.Str::uuid7());
    File::ensureDirectoryExists($this->workspace);
    foreach (['kept', 'plugin', 'deleted', 'draft', 'mobile'] as $name) {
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
    foreach (['plugin.md' => 'team/.obsidian/plugins/x/README.md', 'deleted.md' => '.Trash-1000/deleted.md', 'draft.md' => '.history/draft.md', 'mobile.md' => '.obsidian-mobile/mobile.md'] as $from => $to) {
        foreach (['items', 'item_revisions', 'item_changes'] as $table) {
            DB::table($table)->where('path', $from)->update(['path' => $to]);
        }
    }
});

afterEach(fn () => File::deleteDirectory($this->workspace));

it('lists items from skipped folders and removes nothing without confirmation', function (): void {
    $this->artisan('instituta:purge-skipped-folders')
        ->expectsOutputToContain('team/.obsidian/plugins/x/README.md')
        ->expectsConfirmation('Remove these 4 paths and their history? Files in the repositories stay as they are.', 'no')
        ->expectsOutputToContain('Nothing was removed.')
        ->assertSuccessful();

    expect(Item::query()->count())->toBe(5)->and(ItemRevision::query()->count())->toBe(5);
});

it('removes confirmed items with their search rows and history and keeps the rest', function (): void {
    $this->artisan('instituta:purge-skipped-folders')
        ->expectsConfirmation('Remove these 4 paths and their history? Files in the repositories stay as they are.', 'yes')
        ->assertSuccessful();

    expect(Item::query()->pluck('path')->all())->toBe(['kept.md'])
        ->and(ItemRevision::query()->pluck('path')->all())->toBe(['kept.md'])
        ->and(ItemChange::query()->pluck('path')->all())->toBe(['kept.md'])
        ->and(DB::table('vault_version_items')->count())->toBe(1);

    if (DB::getDriverName() === 'sqlite') {
        expect(DB::table('item_sections_fts')->distinct()->pluck('item_id')->all())->toBe(Item::query()->pluck('id')->all());
    }

    $this->artisan('instituta:purge-skipped-folders')->expectsOutputToContain('No indexed item')->assertSuccessful();
    expect(app(SourceSyncService::class)->sync($this->source->fresh())['items_upserted'])->toBe(5);
});

it('removes history that a later sync left behind', function (): void {
    Item::query()->where('path', '!=', 'kept.md')->delete();

    $this->artisan('instituta:purge-skipped-folders', ['--force' => true])->assertSuccessful();

    expect(ItemRevision::query()->pluck('path')->all())->toBe(['kept.md']);
});

it('leaves a source alone while its sync runs', function (): void {
    $lock = app(SourceSyncService::class)->lockFor($this->source->id);
    $lock->get();

    try {
        $this->artisan('instituta:purge-skipped-folders', ['--force' => true])
            ->expectsOutputToContain('Synthetic vault')
            ->assertFailed();
    } finally {
        $lock->release();
    }

    expect(Item::query()->count())->toBe(5);
});

it('ignores paths that people chose in the in-app store', function (): void {
    Source::query()->whereKey($this->source->id)->update(['provider' => SourceProviderEnum::Native]);

    $this->artisan('instituta:purge-skipped-folders')->expectsOutputToContain('No indexed item')->assertSuccessful();
});

it('purges exactly the folders that the reader skips', function (string $path, bool $isSkipped): void {
    Item::query()->where('path', 'kept.md')->update(['path' => $path]);

    $this->artisan('instituta:purge-skipped-folders', ['--force' => true])->assertSuccessful();

    expect((new SecretPiiScanner)->skipReasonForPath($path) !== null)->toBe($isSkipped)
        ->and(Item::query()->where('path', $path)->exists())->toBe(! $isSkipped);
})->with([
    ...array_map(static fn (string $folder): array => ['a/'.$folder.'/b/note.md', true], [...SecretPiiScanner::TOOL_FOLDERS, ...SecretPiiScanner::TOOL_FOLDER_PREFIXES]),
    ['.TRASH-501/note.md', true],
    ['notes.obsidian/note.md', false],
    ['.obsidian-notes.md', false],
    ['.vscode-tips/note.md', false],
    ['my.history/note.md', false],
]);
