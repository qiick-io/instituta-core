<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\File;

const BRAIN_HEALTH_FIX_SNIPPET = 'An entry outside your access counts as missing.';
const BRAIN_HEALTH_LONG_LINK_PATH = 'rules/app-ui-remove-comments-or-characters-hidden-in-rendered-markdown-to-restore-trust.md';

/**
 * Brain health on the dashboard: one table with horizontal scroll on phones.
 */
beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    config(['instituta.ingest.local_source_roots' => [
        base_path('tests/Unit/Brain/Fixtures'),
        storage_path('framework/testing'),
        database_path('demo'),
    ]]);

    $this->brainPath = storage_path('framework/testing/health-browser-'.uniqid());
    File::copyDirectory(base_path('tests/Unit/Brain/Fixtures/native'), $this->brainPath);
    File::put($this->brainPath.'/rules/linked.md', "---\ntitle: Linked\narea: rules\n---\n\n# Linked\n\nSee [the missing rule](missing-rule.md).\n");
    File::put($this->brainPath.'/rules/old-voice.md', "---\ntitle: Old voice\narea: rules\nstatus: superseded\nsuperseded_by: rules/no-such-voice\n---\n\n# Old voice\n\nFormal.\n");
    File::put(
        $this->brainPath.'/'.BRAIN_HEALTH_LONG_LINK_PATH,
        "---\ntitle: Hidden markdown trust\narea: rules\n---\n\n# Hidden markdown trust\n\nSee [missing](missing-long-target.md).\n",
    );

    $organisation = Organisation::factory()->create();
    $source = app(SourceRegistryService::class)->add(
        $organisation,
        'Fixture',
        SourceProviderEnum::Local,
        localPath: $this->brainPath,
        ref: null,
        isShared: true,
    );
    app(SourceSyncService::class)->sync($source->fresh());

    $this->owner = User::factory()->create(['locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($this->owner, $organisation, RoleEnum::Owner);
});

afterEach(function (): void {
    File::deleteDirectory($this->brainPath);
});

/**
 * @return array{page: mixed, screenshotName: string}
 */
function visitBrainHealthDashboard(int $width, int $height, string $screenshotName): array
{
    $page = visit(route('dashboard', absolute: false))
        ->waitForText('Brain health')
        ->assertScript(<<<'JS'
          () => {
              const cards = [...document.querySelectorAll('[data-slot="card"]')];
              const card = cards.find((element) =>
                  element.textContent?.includes('Brain health'),
              );
              card?.scrollIntoView({ block: 'start' });
              return card !== undefined;
          }
          JS)
        ->waitForText(BRAIN_HEALTH_LONG_LINK_PATH)
        ->waitForText(BRAIN_HEALTH_FIX_SNIPPET)
        ->resize($width, $height);

    return ['page' => $page, 'screenshotName' => $screenshotName];
}

it('scrolls the brain health table horizontally at phone width without column overlap', function (): void {
    $this->actingAs($this->owner);

    $visit = visitBrainHealthDashboard(320, 900, 'brain-health-full-320');

    $visit['page']
        ->screenshot(true, $visit['screenshotName'])
        ->assertScript(<<<'JS'
            () => {
                const table = document.querySelector(
                    '[data-testid="brain-health-issues-table"]',
                );
                if (!table) {
                    return false;
                }

                const container = table.closest('[data-slot="table-container"]');
                if (!container) {
                    return false;
                }

                if (container.scrollWidth <= container.clientWidth + 1) {
                    return false;
                }

                if (document.documentElement.scrollWidth > window.innerWidth + 1) {
                    return false;
                }

                const longPath = [...table.querySelectorAll(
                    '[data-testid="brain-health-issue-path"]',
                )].find((element) =>
                    element.textContent?.includes('app-ui-remove-comments'),
                );
                if (!longPath) {
                    return false;
                }

                const row = longPath.closest('tr');
                if (!row) {
                    return false;
                }

                const cells = row.querySelectorAll('td');
                if (cells.length < 3) {
                    return false;
                }

                const badge = cells[0].querySelector('[data-slot="badge"]');
                if (!badge) {
                    return false;
                }

                const badgeBox = badge.getBoundingClientRect();
                const whereBox = cells[1].getBoundingClientRect();
                const fixBox = cells[2].getBoundingClientRect();
                if (badgeBox.right > whereBox.left + 1) {
                    return false;
                }
                if (whereBox.right > fixBox.left + 1) {
                    return false;
                }

                return fixBox.width > 100;
            }
            JS)
        ->assertNoJavaScriptErrors();
});

it('wraps brain health columns in the desktop table', function (): void {
    $this->actingAs($this->owner);

    $visit = visitBrainHealthDashboard(1440, 900, 'brain-health-full-1440');

    $visit['page']
        ->screenshot(true, $visit['screenshotName'])
        ->assertScript(<<<'JS'
            () => {
                const table = document.querySelector(
                    '[data-testid="brain-health-issues-table"]',
                );
                if (!table) {
                    return false;
                }

                const longPath = [...table.querySelectorAll('[data-testid="brain-health-issue-path"]')].find(
                    (element) => element.textContent?.includes('app-ui-remove-comments'),
                );
                if (!longPath) {
                    return false;
                }

                const row = longPath.closest('tr');
                if (!row) {
                    return false;
                }

                const cells = row.querySelectorAll('td');
                if (cells.length < 3) {
                    return false;
                }

                const badge = cells[0].querySelector('[data-slot="badge"]');
                if (!badge) {
                    return false;
                }

                const badgeBox = badge.getBoundingClientRect();
                const whereBox = cells[1].getBoundingClientRect();
                const fixBox = cells[2].getBoundingClientRect();
                if (badgeBox.right > whereBox.left + 1) {
                    return false;
                }
                if (whereBox.right > fixBox.left + 1) {
                    return false;
                }

                return fixBox.width > 120;
            }
            JS)
        ->assertNoJavaScriptErrors();
});
