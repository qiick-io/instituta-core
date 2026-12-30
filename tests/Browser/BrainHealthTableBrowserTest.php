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

/**
 * Brain health on the dashboard: stacked rows on phones, wrapping table on desktop.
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
        ->waitForText('rules/old-voice.md')
        ->waitForText(BRAIN_HEALTH_FIX_SNIPPET)
        ->resize($width, $height)
        ->waitForText('Bad superseded_by');

    return ['page' => $page, 'screenshotName' => $screenshotName];
}

it('stacks brain health issues without overlap at phone width', function (): void {
    $this->actingAs($this->owner);

    $visit = visitBrainHealthDashboard(320, 900, 'brain-health-full-320');

    $visit['page']
        ->screenshot(true, $visit['screenshotName'])
        ->assertScript(<<<'JS'
            () => {
                const list = document.querySelector(
                    '[data-testid="brain-health-issues-list"]',
                );
                if (!list || getComputedStyle(list).display === 'none') {
                    return false;
                }

                const table = document.querySelector(
                    '[data-testid="brain-health-issues-table"]',
                );
                if (table && getComputedStyle(table).display !== 'none') {
                    return false;
                }

                const row = list.querySelector(
                    '[data-testid="brain-health-issue-row"]',
                );
                if (!row) {
                    return false;
                }

                const badge = row.querySelector('[data-slot="badge"]');
                const path = row.querySelector(
                    '[data-testid="brain-health-issue-path"]',
                );
                if (!badge || !path) {
                    return false;
                }

                const badgeBox = badge.getBoundingClientRect();
                const pathBox = path.getBoundingClientRect();
                if (badgeBox.bottom > pathBox.top + 2) {
                    return false;
                }

                const paragraphs = row.querySelectorAll('p');
                if (paragraphs.length < 2) {
                    return false;
                }

                const fixBox = paragraphs[paragraphs.length - 1].getBoundingClientRect();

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
                if (!table || getComputedStyle(table).display === 'none') {
                    return false;
                }

                const list = document.querySelector(
                    '[data-testid="brain-health-issues-list"]',
                );
                if (list && getComputedStyle(list).display !== 'none') {
                    return false;
                }

                const row = table.querySelector('tbody tr');
                if (!row) {
                    return false;
                }

                const cells = row.querySelectorAll('td');
                if (cells.length < 3) {
                    return false;
                }

                const badge = cells[0].querySelector('[data-slot="badge"]');
                const path = cells[1].querySelector(
                    '[data-testid="brain-health-issue-path"]',
                );
                if (!badge || !path) {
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
