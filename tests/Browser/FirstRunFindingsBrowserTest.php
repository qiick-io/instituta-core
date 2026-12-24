<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

it('shows a guest permission error title and description once', function (string $scheme): void {
    Route::middleware('web')->get('/__test/guest-forbidden', fn () => abort(403));

    $pending = visit('/__test/guest-forbidden');
    ($scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())
        ->assertCount('css=h1', 1)
        ->assertSee('You do not have permission')
        ->assertSee('This page needs a different role or permission.')
        ->assertScript(<<<'JS'
            () => document.querySelector('main').textContent
                .split('This page needs a different role or permission.').length - 1
            JS, 1)
        ->assertSeeLink('Sign in')
        ->assertNoAccessibilityIssues(1);
})->with(['light', 'dark']);

it('focuses an empty required time zone and saves the searched value', function (string $scheme): void {
    $account = User::factory()->create(['locale' => 'en', 'timezone' => '']);
    $this->actingAs($account);

    $pending = visit(route('profile.edit', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $save = '[data-test="update-profile-button"]';

    $page->assertAttribute('#timezone', 'aria-required', 'true')
        ->click($save)
        ->assertScript('() => document.activeElement.id === "timezone"', true)
        ->assertMissing('#timezone-error')
        ->click('#timezone');

    $browserPage = $page->page();
    $browserPage->getByRole('dialog')->getByRole('combobox')->fill('Europe/Rome');
    $browserPage->getByRole('option', ['name' => 'Europe/Rome', 'exact' => true])->click();
    $page->click('#locale');
    $browserPage->getByRole('option', ['name' => 'Italiano', 'exact' => true])->click();

    $page->assertScript(<<<'JS'
        () => {
            const form = document.getElementById('timezone').form;
            const fields = new FormData(form);
            return fields.get('locale') === 'it' && fields.get('timezone') === 'Europe/Rome';
        }
        JS, true)
        ->click($save)
        ->waitForText('Saved')
        ->assertNoJavaScriptErrors();

    $account->refresh();
    expect($account->timezone)->toBe('Europe/Rome')
        ->and($account->locale)->toBe('it');
})->with(['light', 'dark']);

it('issues, rotates and revokes an agent key with one-time secrets and a fresh create form', function (string $scheme): void {
    config(['instituta.mcp.api_key_max_lifetime_days' => 365]);
    $account = User::factory()->create(['locale' => 'en']);
    $organisation = Organisation::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($account, $organisation, RoleEnum::Owner);
    $this->actingAs($account);

    $expiry = 'input[placeholder="11/24/2026 14:30"]';
    $calendar = '[aria-label="Choose date for Expires"]';
    $submit = 'button[type="submit"][form="api-key-create-form"]';
    $secretDialog = '[data-test="api-key-secret-dialog"]';
    $secretValue = '[data-test="api-key-secret-value"]';
    $acknowledge = '[data-test="api-key-secret-acknowledge"]';
    $done = '[data-test="api-key-secret-done"]';
    $defaultDatePrefix = now()->addDays(90)->format('m/d/Y');
    $date = now()->addMonthNoOverflow();
    $expiryText = $date->format('m/d/Y').' 14:30';
    $pending = visit(route('api-keys.index', absolute: false))->withLocale('it-IT');
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->click('Create API key')
        ->assertAttribute('css=html', 'lang', 'en')
        ->assertNotPresent('input[type="date"], input[type="datetime-local"], input[type="time"]')
        ->assertScript(<<<JS
            () => {
                const input = document.querySelector('input[placeholder="11/24/2026 14:30"]');
                return Boolean(input?.value?.startsWith('{$defaultDatePrefix}'));
            }
            JS, true)
        ->assertSee('Name the key after the client that uses it, pick what it may do, and set a required expiry within 365 days.')
        ->assertSee('Format: 11/24/2026 14:30 (UTC).')
        ->assertPresent('[id$="-brain"][data-slot="select-trigger"]')
        ->assertSee('Brain access')
        ->click('button'.$calendar)
        ->assertVisible('[role="dialog"]'.$calendar)
        ->assertVisible('[aria-label="Go to the next month"]')
        ->keys('[role="dialog"]'.$calendar.' button[tabindex="0"]', 'Escape')
        ->assertMissing('[role="dialog"]'.$calendar)
        ->assertScript('() => document.activeElement.matches(\'button[aria-label="Choose date for Expires"]\')', true)
        ->type('#api-key-create-form-name', 'Calendar expiry test')
        ->type('#api_key_agent_name', 'Calendar expiry agent');

    $browserPage = $page->page();
    $browserPage->locator('#api_key_principal')->scrollIntoViewIfNeeded();
    $browserPage->locator('#api_key_principal')->click();
    $browserPage->getByRole('option', ['name' => 'Me', 'exact' => true])->click();

    $page->assertScript(<<<JS
            () => {
                const input = document.querySelector('input[placeholder="11/24/2026 14:30"]');
                return Boolean(input?.value?.startsWith('{$defaultDatePrefix}'));
            }
            JS, true)
        ->type($expiry, '')
        ->click($submit)
        ->assertSee('Enter a value.');

    $browserPage->locator('#api_key_principal')->click();
    $browserPage->getByRole('option', ['name' => 'A new agent', 'exact' => true])->click();

    $page->type('#api_key_agent_name', 'Calendar expiry agent')
        ->type($expiry, now()->addDays(366)->format('m/d/Y').' 14:30')
        ->click($submit)
        ->assertSee('Enter a value on or before ')
        ->type($expiry, '31/12/2030')
        ->click($submit)
        ->assertSee('Enter a valid value in this format: 11/24/2026 14:30.');

    expect(ApiKey::query()->count())->toBe(0);

    $page->type($expiry, $expiryText)
        ->click($submit);
    confirmBrowserIdentity($page)
        ->waitForText('Copy the key for “Calendar expiry test”')
        ->assertAttribute($secretDialog, 'role', 'alertdialog')
        ->assertVisible($secretDialog.' button[aria-label="Copy the key"]')
        ->assertDisabled($done)
        ->keys($secretValue, 'Escape')
        ->assertVisible($secretDialog)
        ->assertScript(<<<'JS'
            () => {
                const secret = document.querySelector('[data-test="api-key-secret-value"]');
                return secret.value.startsWith('ins_test_')
                    && !JSON.stringify(history.state).includes(secret.value);
            }
            JS)
        ->click($acknowledge)
        ->assertEnabled($done)
        ->click($done)
        ->assertMissing($secretDialog.'[data-state="open"]')
        ->click('Create API key')
        ->assertValue('#api-key-create-form-name', '')
        ->assertValue('#api_key_agent_name', '')
        ->assertScript(<<<JS
            () => {
                const input = document.querySelector('input[placeholder="11/24/2026 14:30"]');
                return Boolean(input?.value?.startsWith('{$defaultDatePrefix}'));
            }
            JS, true)
        ->assertScript(<<<'JS'
            () => document.querySelector('[id$="-brain"][data-slot="select-trigger"]')?.textContent?.includes('Read') === true
            JS, true)
        ->click('Cancel');

    $key = ApiKey::query()->sole();
    expect($key->expires_at?->toDateString())->toBe($date->toDateString());

    $panel = '[data-test="api-key-detail-drawer"]';
    $row = $browserPage->locator('tbody tr')->first();
    $row->getByText('brain: read', true)->waitFor();
    $row->getByText('Calendar expiry test', true)->click();
    $detail = $browserPage->locator($panel);
    $detail->getByText('This key can')->first()->waitFor();
    $browserPage->locator(':focus')->press('Escape');
    $detail->waitFor(['state' => 'detached']);

    $page->click('[data-test="api-key-rotate"]');
    confirmBrowserIdentity($page)
        ->waitForText('Copy the new secret for “Calendar expiry test”')
        ->assertDisabled($done)
        ->click($acknowledge)
        ->click($done)
        ->assertMissing($secretDialog.'[data-state="open"]')
        ->click('[data-test="api-key-revoke"]')
        ->waitForText('Revoke “Calendar expiry test”?')
        ->click('Revoke');
    confirmBrowserIdentity($page);
    $revokedBadge = $page->page()->locator('tbody')->getByText('Revoked', true);
    $revokedBadge->waitFor();

    $page->assertSeeIn('css=tbody', 'Revoked')
        ->click('nav[aria-label="Settings"] a[href$="/profile"]');
    $page->page()->locator('#appearance')->waitFor();
    $page->back();
    $revokedBadge->waitFor();

    $page->assertMissing($secretDialog)
        ->assertSeeIn('css=tbody', 'Revoked')
        ->assertNoJavaScriptErrors();

    expect($key->fresh()->key_hash)->not->toBe($key->key_hash)
        ->and($key->fresh()->revoked_at)->not->toBeNull();
})->with(['light', 'dark']);

it('keeps canonical settings navigation and one API keys link on a narrow screen', function (string $scheme): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $account = grantInstanceSuperAdmin(User::factory()->create(['locale' => 'en']));
    $organisation = Organisation::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($account, $organisation, RoleEnum::Owner);
    ApiKey::factory()->create([
        'name' => 'Browser check key',
        'owner_principal_id' => $principal->id,
        'scope_id' => $organisation->id]);
    $this->actingAs($account);

    $pending = visit(route('api-keys.index', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->resize(390, 844)
        ->assertSee('Manage your account and settings.')
        ->assertScript(<<<'JS'
            () => [...document.querySelectorAll('nav[aria-label="Settings"] a')]
                .map((link) => link.textContent.trim())
            JS, ['Profile', 'Security', 'Sessions', 'Connected apps', 'API keys', 'General', 'Localization',
            'Authentication & Security', 'Mail', 'Appearance', 'Sidebar', 'Performance', 'Integrations', 'Roles', 'Permissions',
            'Jobs', 'System', 'Models', 'Tools', 'Sources', 'Agent lessons', 'Report a Bug'])
        ->assertAttribute('nav[aria-label="Settings"] a[href$="/api-keys"]', 'aria-current', 'page')
        ->assertScript(<<<'JS'
            async () => {
                const panel = document.querySelector('[data-slot="table-panel-scroll"]');
                const first = panel.querySelector('tbody td[data-pinned="left"]');
                const last = panel.querySelector('tbody td[data-pinned="right"]');
                const left = first.getBoundingClientRect().left;
                const right = last.getBoundingClientRect().right;
                panel.scrollLeft = panel.scrollWidth;
                await new Promise(requestAnimationFrame);
                return panel.scrollLeft > 0
                    && Math.abs(first.getBoundingClientRect().left - left) < 1
                    && Math.abs(last.getBoundingClientRect().right - right) < 1
                    && document.documentElement.scrollWidth === innerWidth;
            }
            JS)
        ->click('Create API key')
        ->assertVisible('button[form="api-key-create-form"]')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('shows translated password strength and policy copy in New user', function (string $scheme): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()));

    $pending = visit(route('users.index', absolute: false));
    ($scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())
        ->click('New user')
        ->assertSeeIn('[role="dialog"]', 'Password strength')
        ->assertSeeIn('[role="dialog"]', 'Weak')
        ->assertSeeIn('[role="dialog"]', 'Use at least 15 characters, up to 128.')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('keeps the translated row hint off the page and opens a Users row with the keyboard', function (string $scheme, string $key): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create(['locale' => 'it'])));

    $hint = 'Premi Invio o la barra spaziatrice per aprire questa riga.';
    $row = 'tbody tr[aria-keyshortcuts="Enter Space"]';
    $pending = visit(route('users.index', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->assertDontSee($hint)
        ->assertScript(<<<'JS'
            () => {
                const row = document.querySelector('tbody tr[aria-keyshortcuts="Enter Space"]');
                const hint = document.getElementById(row.getAttribute('aria-describedby'));
                return hint.hidden && hint.textContent.trim();
            }
            JS, $hint)
        ->keys($row, $key)
        ->assertSeeIn('[role="dialog"]', 'Modifica utente');
})->with([['light', 'Enter'], ['dark', 'Space']]);

it('names the mobile navigation only while open and labels a development build', function (string $scheme): void {
    config(['app.version' => 'dev']);
    $this->actingAs(User::factory()->create());

    $trigger = '[data-sidebar="trigger"]';
    $sheet = '[role="dialog"][data-mobile="true"]';
    $pending = visit(route('dashboard', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->resize(390, 844)
        ->assertMissing('[data-slot="sheet-title"]')
        ->assertMissing($sheet)
        ->click($trigger)
        ->assertPresent($sheet.' [data-slot="sheet-title"][hidden]')
        ->assertScript(<<<'JS'
            () => {
                const sheet = document.querySelector('[role="dialog"][data-mobile="true"]');
                return document.getElementById(sheet.getAttribute('aria-labelledby')).textContent;
            }
            JS, 'Main navigation')
        ->assertSee('dev')
        ->assertAttribute('[data-test="realtime-connection-dot"]', 'aria-label', 'Realtime off')
        ->assertNoAccessibilityIssues(1)
        ->keys($sheet, 'Escape')
        ->assertMissing($sheet)
        ->assertScript('() => document.activeElement.matches(\'[data-sidebar="trigger"]\')', true);
})->with(['light', 'dark']);
