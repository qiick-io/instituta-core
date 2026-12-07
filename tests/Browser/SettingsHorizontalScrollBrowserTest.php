<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

/**
 * Settings panes must never scroll sideways: list tables keep overflow inside
 * TablePanel, and PageHeader's -m-1 focus-ring inset must not widen the pane
 * (#511). `overflow-x: hidden` can leave scrollWidth > clientWidth while still
 * refusing to scroll, so we probe scrollLeft rather than comparing widths alone.
 */
function assertSettingsPaneDoesNotScrollSideways($page): void
{
    $page->assertScript(<<<'JS'
        () => {
            const documentElement = document.scrollingElement;
            const settingsContent = document.querySelector('[data-test="settings-content"]');

            if (documentElement === null || settingsContent === null) {
                return false;
            }

            if (documentElement.scrollWidth > documentElement.clientWidth + 1) {
                return false;
            }

            const previousScrollLeft = settingsContent.scrollLeft;
            settingsContent.scrollLeft = previousScrollLeft + 200;
            const scrolled = settingsContent.scrollLeft > previousScrollLeft;
            settingsContent.scrollLeft = previousScrollLeft;

            return !scrolled;
        }
        JS);
}

/**
 * Seed an organisation owner with a long-named API key so the keys table
 * (FilterBar + DataTable) is the page that used to scroll the settings pane.
 *
 * @return array{0: User, 1: Organisation}
 */
function settingsOverflowOwner(): array
{
    $owner = grantInstanceSuperAdmin(User::factory()->create(['locale' => 'en']));
    $organisation = Organisation::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute(
        $owner,
        $organisation,
        RoleEnum::Owner,
    );
    $principal->update([
        'name' => 'Agent with an unusually long principal display name for overflow checks',
    ]);
    ApiKey::factory()->create([
        'name' => 'Very long API key name that should truncate inside the sticky name column without widening the settings pane',
        'owner_principal_id' => $principal->id,
        'scope_id' => $organisation->id,
    ]);

    return [$owner, $organisation];
}

it('updates the API key access preview when the selected scope changes', function (string $mode): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    [$owner] = settingsOverflowOwner();
    $this->actingAs($owner);

    $pending = visit(route('api-keys.index', absolute: false));
    $page = $mode === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

    $page->click('[data-test="api-key-create-open"]')->click('button[id$="-brain"]');
    $page->page()->getByRole('option', ['name' => 'Read', 'exact' => true])->click();
    $page->waitForText('It cannot open or approve proposals, change settings or act as you.')
        ->click('button[id$="-brain"]');
    $page->page()->getByRole('option', ['name' => 'Write', 'exact' => true])->click();
    $page->waitForText('This key can read the brain, report gaps and open or edit its change proposals.')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('keeps settings pages from scrolling horizontally at desktop and 390px', function (string $mode, string $pathName): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    [$owner] = settingsOverflowOwner();
    $this->actingAs($owner);

    $paths = [
        'profile' => route('profile.edit', absolute: false),
        'sessions' => route('sessions.index', absolute: false),
        'roles' => route('roles.index', absolute: false),
        'api-keys' => route('api-keys.index', absolute: false),
    ];

    $pending = visit($paths[$pathName]);
    $page = $mode === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

    $page->assertPresent('[data-test="settings-content"]')
        ->assertNoJavaScriptErrors();
    assertSettingsPaneDoesNotScrollSideways($page);

    $page->resize(390, 844);
    assertSettingsPaneDoesNotScrollSideways($page);
})->with(['light', 'dark'])->with(['profile', 'sessions', 'roles', 'api-keys']);

it('keeps sticky name and actions while the API keys table scrolls inside its panel', function (string $mode): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    [$owner] = settingsOverflowOwner();
    $this->actingAs($owner);

    $pending = visit(route('api-keys.index', absolute: false));
    $page = $mode === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->resize(390, 844)
        ->assertPresent('[data-slot="table-panel-scroll"]')
        ->assertScript(<<<'JS'
            async () => {
                const panel = document.querySelector('[data-slot="table-panel-scroll"]');
                const settingsContent = document.querySelector('[data-test="settings-content"]');
                const first = panel?.querySelector('tbody td[data-pinned="left"]');
                const last = panel?.querySelector('tbody td[data-pinned="right"]');

                if (!panel || !settingsContent || !first || !last) {
                    return false;
                }

                const previousScrollLeft = settingsContent.scrollLeft;
                settingsContent.scrollLeft = previousScrollLeft + 200;
                const settingsScrolled = settingsContent.scrollLeft > previousScrollLeft;
                settingsContent.scrollLeft = previousScrollLeft;

                if (settingsScrolled || document.scrollingElement.scrollWidth > document.scrollingElement.clientWidth + 1) {
                    return false;
                }

                const left = first.getBoundingClientRect().left;
                const right = last.getBoundingClientRect().right;
                panel.scrollLeft = panel.scrollWidth;
                await new Promise(requestAnimationFrame);

                return panel.scrollLeft > 0
                    && Math.abs(first.getBoundingClientRect().left - left) < 1
                    && Math.abs(last.getBoundingClientRect().right - right) < 1;
            }
            JS)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
