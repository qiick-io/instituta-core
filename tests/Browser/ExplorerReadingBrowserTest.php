<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\StructuredRow;
use App\Models\StructuredTable;
use App\Models\User;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;

/**
 * The Explorer's reading view of a markdown file. Runs in the CI browser job with the other
 * administration suites (wired in `.github/workflows/ci.yml`).
 */
beforeEach(function (): void {
    config(['instituta.ingest.local_source_roots' => [storage_path('framework/testing')]]);
});

it('shows a heading-only section as its heading, never as raw markdown', function (): void {
    Queue::fake();
    $sourcePath = storage_path('framework/testing/browser-reading-'.uniqid());
    File::ensureDirectoryExists($sourcePath.'/rules');
    File::put($sourcePath.'/rules/coding.md', "---\ntitle: Portal coding rules\ntype: rule\n---\n\n# Portal coding rules\n\n## Stack\n\nLaravel with Livewire.\n");

    $organisation = Organisation::factory()->create();
    $source = app(SourceRegistryService::class)->add(
        organisation: $organisation,
        name: 'Browser fixture',
        provider: SourceProviderEnum::Local,
        localPath: $sourcePath,
        ref: null,
        path: null,
        isShared: true,
    );
    app(SourceSyncService::class)->sync($source->fresh());

    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $this->actingAs($owner);

    $coding = Item::query()->where('path', 'rules/coding.md')->sole();

    visit(route('explorer.show', $coding->id, absolute: false))
        ->assertSee('Laravel with Livewire.')
        ->assertDontSee('# Portal coding rules')
        ->assertNoJavaScriptErrors();

    File::deleteDirectory($sourcePath);
});

it('names a neighbourhood node in a tooltip on hover', function (): void {
    Queue::fake();
    $sourcePath = storage_path('framework/testing/browser-neighbourhood-'.uniqid());
    File::ensureDirectoryExists($sourcePath.'/rules');
    File::ensureDirectoryExists($sourcePath.'/decisions');
    File::put($sourcePath.'/rules/coding.md', "---\ntitle: Portal coding rules\ntype: rule\n---\n\n# Portal coding rules\n\nLaravel with Livewire.\n");
    File::put($sourcePath.'/decisions/inertia.md', "---\ntitle: Inertia over a separate SPA\ntype: decision\n---\n\n# Inertia over a separate SPA\n\nSee [Coding rules](../rules/coding.md).\n");

    $organisation = Organisation::factory()->create();
    $source = app(SourceRegistryService::class)->add(
        organisation: $organisation,
        name: 'Browser fixture',
        provider: SourceProviderEnum::Local,
        localPath: $sourcePath,
        ref: null,
        path: null,
        isShared: true,
    );
    app(SourceSyncService::class)->sync($source->fresh());

    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $this->actingAs($owner);

    $decision = Item::query()->where('path', 'decisions/inertia.md')->sole();

    visit(route('explorer.show', $decision->id, absolute: false))
        ->hover('svg a[aria-label="Portal coding rules"]')
        ->assertSee('rules/coding')
        ->assertNoJavaScriptErrors();

    File::deleteDirectory($sourcePath);
});

it('toggles structured tables from the keyboard and keeps a wide table scrollable', function (): void {
    Queue::fake();
    $sourcePath = storage_path('framework/testing/browser-structured-tables-'.uniqid());
    File::ensureDirectoryExists($sourcePath.'/rules');
    File::put($sourcePath.'/rules/coding.md', "---\ntitle: Portal coding rules\ntype: rule\n---\n\n# Portal coding rules\n\nLaravel with Livewire.\n");

    $organisation = Organisation::factory()->create();
    $source = app(SourceRegistryService::class)->add(
        organisation: $organisation,
        name: 'Browser fixture',
        provider: SourceProviderEnum::Local,
        localPath: $sourcePath,
        ref: null,
        path: null,
        isShared: true,
    );
    app(SourceSyncService::class)->sync($source->fresh());

    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $this->actingAs($owner);

    $coding = Item::query()->where('path', 'rules/coding.md')->sole();
    $wideCell = str_repeat('wide-column-value-', 12);
    $columns = [
        'name',
        'token_one',
        'token_two',
        'token_three',
        'token_four',
        'token_five',
        'token_six',
        'token_seven',
        'token_eight',
    ];
    $table = StructuredTable::factory()->create([
        'item_id' => $coding->id,
        'organisation_id' => $coding->organisation_id,
        'company_id' => $coding->company_id,
        'product_id' => $coding->product_id,
        'table_key' => 'tokens',
        'columns' => $columns,
        'position' => 0,
    ]);
    StructuredRow::factory()->create([
        'structured_table_id' => $table->id,
        'item_id' => $coding->id,
        'organisation_id' => $coding->organisation_id,
        'company_id' => $coding->company_id,
        'product_id' => $coding->product_id,
        'values' => [
            'name' => 'primary',
            'token_one' => $wideCell,
            'token_two' => $wideCell,
            'token_three' => $wideCell,
            'token_four' => $wideCell,
            'token_five' => $wideCell,
            'token_six' => $wideCell,
            'token_seven' => $wideCell,
            'token_eight' => $wideCell,
        ],
        'position' => 0,
    ]);

    $trigger = '[data-slot="collapsible-trigger"]:has-text("Structured tables")';
    $scrollRegion = '[data-slot="table-container"][role="region"]';

    $page = visit(route('explorer.show', $coding->id, absolute: false))
        ->resize(1440, 900)
        ->assertSee('Structured tables')
        ->assertSee('token_eight')
        ->assertAttribute($trigger, 'aria-expanded', 'true')
        ->assertPresent($scrollRegion);

    $page->assertScript(<<<'JS'
        () => {
            const region = document.querySelector('[data-slot="table-container"][role="region"]');
            if (!region) {
                return false;
            }

            return region.clientWidth < 900
                && region.scrollWidth > region.clientWidth + 40
                && region.tabIndex === 0;
        }
        JS);

    $page->keys($trigger, 'Enter')
        ->assertAttribute($trigger, 'aria-expanded', 'false')
        ->assertMissing($scrollRegion)
        ->keys($trigger, 'Space')
        ->assertAttribute($trigger, 'aria-expanded', 'true')
        ->assertPresent($scrollRegion);

    $page->keys($scrollRegion, 'ArrowRight')
        ->assertScript(<<<'JS'
            () => {
                const region = document.querySelector('[data-slot="table-container"][role="region"]');
                return region instanceof HTMLElement && region.scrollLeft > 0;
            }
            JS)
        ->assertNoJavaScriptErrors();

    File::deleteDirectory($sourcePath);
});
