<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Pest\Browser\Api\PendingAwaitablePage;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

/**
 * The shell can clip overflow before it reaches the document. Check the
 * header and table pages for clipped controls as well as page-level scrolling.
 */
function assertSettingsPaneDoesNotScrollSideways(PendingAwaitablePage $page): void
{
    $page->assertScript(<<<'JS'
        () => {
            const documentElement = document.scrollingElement;
            const settingsContent = document.querySelector('[data-test="settings-content"]');
            const header = document.querySelector('#main-content > header');
            const headerActions = header?.lastElementChild;
            const regions = [documentElement, header, headerActions];

            if (!settingsContent || regions.some(region => !region || region.scrollWidth > region.clientWidth + 1)) {
                return false;
            }

            const previousScrollLeft = settingsContent.scrollLeft;
            settingsContent.scrollLeft += 200;
            const hasSettingsScroll = settingsContent.scrollLeft !== previousScrollLeft;
            settingsContent.scrollLeft = previousScrollLeft;

            const tablePanel = settingsContent.querySelector('[data-slot="table-panel-scroll"]');

            return !hasSettingsScroll
                && (!tablePanel || settingsContent.scrollWidth <= settingsContent.clientWidth + 1);
        }
        JS);
}

/**
 * Long scope and key names exercise shrinking in the header and pinned table
 * column. A second browser keeps the Sessions table and its actions populated.
 */
function settingsOverflowOwner(): User
{
    $owner = grantInstanceSuperAdmin(User::factory()->create(['locale' => 'en']));
    $organisation = Organisation::factory()->create([
        'name' => 'An organisation with a deliberately long display name',
    ]);
    $principal = app(GrantOrganisationAccessAction::class)->execute(
        $owner,
        $organisation,
        RoleEnum::Owner,
    );
    $principal->update([
        'name' => 'Agent with an unusually long principal display name for overflow checks',
    ]);
    ApiKey::factory()->create([
        'name' => str_repeat('LongApiKeyName', 8),
        'owner_principal_id' => $principal->id,
        'scope_id' => $organisation->id,
    ]);

    DB::table('sessions')->insert([
        'id' => 'other-browser',
        'user_id' => $owner->id,
        'ip_address' => '2001:0db8:0000:0000:0000:0000:0000:0001',
        'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0 Safari/537.36',
        'payload' => '',
        'last_activity' => time(),
    ]);

    return $owner;
}

beforeEach(function (): void {
    config(['session.driver' => 'database']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->actingAs(settingsOverflowOwner())
        ->withSession(['auth.password_confirmed_at' => time()]);
});

it('updates the API key access preview when the selected scope changes', function (string $mode): void {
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
    $paths = [
        'profile' => route('profile.edit', absolute: false),
        'sessions' => route('sessions.index', absolute: false),
        'roles' => route('roles.index', absolute: false),
        'api-keys' => route('api-keys.index', absolute: false),
    ];

    $pending = visit($paths[$pathName]);
    $page = $mode === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

    if ($pathName === 'sessions') {
        confirmBrowserIdentity($page, isDialog: false);
    }

    $page->resize(1728, 1117)
        ->assertPresent('[data-test="settings-content"]');
    assertSettingsPaneDoesNotScrollSideways($page);

    $page->resize(390, 844);
    assertSettingsPaneDoesNotScrollSideways($page);
    $page->assertNoJavaScriptErrors();
})->with(['light', 'dark'])->with(['profile', 'sessions', 'roles', 'api-keys']);

it('keeps the first and last columns visible while settings tables scroll inside their panels', function (string $mode, string $route): void {
    $pending = visit(route($route, absolute: false));
    $page = $mode === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    if ($route === 'sessions.index') {
        confirmBrowserIdentity($page, isDialog: false);
    }

    $page->resize(390, 844)
        ->assertPresent('[data-slot="table-panel-scroll"] tbody tr');
    assertSettingsPaneDoesNotScrollSideways($page);
    $page->assertScript(<<<'JS'
        async () => {
            const panel = document.querySelector('[data-slot="table-panel-scroll"]');
            const first = panel?.querySelector('tbody td[data-pinned="left"]');
            const last = panel?.querySelector('tbody td[data-pinned="right"]');

            if (!panel || !first || !last) {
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
})->with(['light', 'dark'])->with(['sessions.index', 'api-keys.index']);
