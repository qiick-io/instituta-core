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

it('uses the app language for API key expiry and submits only a valid localized date', function (string $scheme): void {
    $account = User::factory()->create(['locale' => 'en']);
    $organisation = Organisation::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($account, $organisation, RoleEnum::Owner);
    $this->actingAs($account);

    $expiry = '[data-api-key-expiry] input[type="text"]';
    $calendar = '[aria-label="Choose date for Expires on"]';
    $submit = 'button[type="submit"][form="api-key-create-form"]';
    $date = now()->addMonthNoOverflow();
    $pending = visit(route('api-keys.index', absolute: false))->withLocale('it-IT');
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->click('Create key')
        ->assertAttribute('css=html', 'lang', 'en')
        ->assertAttribute($expiry, 'placeholder', '11/24/2026')
        ->click('button'.$calendar)
        ->assertVisible('[role="dialog"]'.$calendar)
        ->assertVisible('[aria-label="Go to the next month"]')
        ->keys('[role="dialog"]'.$calendar.' button[tabindex="0"]', 'Escape')
        ->assertMissing('[role="dialog"]'.$calendar)
        ->assertScript('() => document.activeElement.matches(\'button[aria-label="Choose date for Expires on"]\')', true)
        ->type('#api_key_name', 'Calendar expiry test')
        ->type('#api_key_agent_name', 'Calendar expiry agent')
        ->type($expiry, '31/12/2030')
        ->click($submit)
        ->assertSee('Enter a valid value in this format: 11/24/2026.');

    expect(ApiKey::query()->count())->toBe(0);

    $page->type($expiry, $date->format('m/d/Y'))
        ->click($submit)
        ->waitForText('Copy the key now')
        ->assertNoJavaScriptErrors();

    expect(ApiKey::query()->sole()->expires_at?->toDateString())->toBe($date->toDateString());
})->with(['light', 'dark']);

it('shows translated password strength and policy copy in New user', function (string $scheme): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()));

    $pending = visit(route('users.index', absolute: false));
    ($scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())
        ->click('New user')
        ->assertSeeIn('[role="dialog"]', 'Password strength')
        ->assertSeeIn('[role="dialog"]', 'Weak')
        ->assertSeeIn('[role="dialog"]', 'Minimum 6 characters. No mixed case, numbers, or symbols required.')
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
        ->assertSee('Development build')
        ->assertAttribute('[data-test="realtime-connection-dot"]', 'aria-label', 'Realtime off')
        ->assertNoAccessibilityIssues(1)
        ->keys($sheet, 'Escape')
        ->assertMissing($sheet)
        ->assertScript('() => document.activeElement.matches(\'[data-sidebar="trigger"]\')', true);
})->with(['light', 'dark']);
