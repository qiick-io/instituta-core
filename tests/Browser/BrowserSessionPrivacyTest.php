<?php

declare(strict_types=1);

use App\Actions\RevokeBrowserSessionsAction;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

/** Use an Inertia visit so Back has a real private history entry to restore. */
function visitPrivateProfileForHistoryTest(User $user, string $appearance = 'light'): mixed
{
    $profile = route('profile.edit', absolute: false);
    $pending = visit('/login');

    return ($appearance === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())
        ->type('email', $user->email)
        ->type('password', 'password')
        ->press('Log in')
        ->assertPathIs('/dashboard')
        ->click('[data-test="sidebar-menu-button"]')
        ->click('[role="menuitem"][href="'.$profile.'"]')
        ->assertPathIs($profile)
        ->assertValue('input[name="email"]', $user->email)
        ->assertScript('window.history.state?.page instanceof ArrayBuffer');
}

/** Reset the test server's shared container so each request reloads the account and session. */
function useDatabaseSessionsForHistoryTest(): void
{
    config(['session.driver' => 'database']);
    app()->terminating(function (): void {
        Auth::forgetGuards();
        Session::forgetDrivers();
        app()->forgetInstance('auth.driver');
        app()->forgetInstance('session.store');
    });
}

/** Leave Profile as the previous entry in the same Inertia document. */
function leavePrivateProfileInHistory(User $user, string $appearance): mixed
{
    $connectedApps = route('mcp-oauth.connected-apps.index', absolute: false);

    return visitPrivateProfileForHistoryTest($user, $appearance)
        ->click('a[href="'.$connectedApps.'"]')
        ->assertPathIs($connectedApps);
}

it('keeps a private page out of reach of Back after signing out', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $page = visitPrivateProfileForHistoryTest($user);

    $page->click('[data-test="sidebar-menu-button"]')
        ->click('[data-test="logout-button"]')
        ->assertPathIs('/login')
        ->back()
        ->assertPathIs('/login')
        ->assertValue('input[name="email"]', '')
        ->assertNoJavaScriptErrors();
});

it('keeps a private page out of reach of Back after account deletion', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $page = visitPrivateProfileForHistoryTest($user)
        ->click('[data-test="delete-user-button"]')
        ->click('[data-test="confirm-delete-user-button"]')
        ->fill('[role="alertdialog"] input[autocomplete="off"]', $user->name);

    confirmBrowserIdentity($page)->assertPathIs('/login')
        ->back()
        ->assertPathIs('/login')
        ->assertValue('input[name="email"]', '');
    $this->assertSoftDeleted($user);
});

it('keeps a private page out of reach of Back after browser session revocation', function (): void {
    useDatabaseSessionsForHistoryTest();
    $user = User::factory()->create(['locale' => 'en']);
    $page = visitPrivateProfileForHistoryTest($user);
    app(RevokeBrowserSessionsAction::class)->afterCredentialsChange($user);

    $page->click('a[href="'.route('mcp-oauth.connected-apps.index', absolute: false).'"]')
        ->assertSee('Log in')
        ->assertPathIs('/login')
        ->back()
        ->assertPathIs('/login')
        ->assertValue('input[name="email"]', '');
});

it('revalidates private history when Back is the first action after an idle timeout', function (string $appearance): void {
    useDatabaseSessionsForHistoryTest();
    $user = User::factory()->create(['locale' => 'en']);
    $page = leavePrivateProfileInHistory($user, $appearance);

    $updated = DB::table('sessions')->where('user_id', $user->getKey())->update([
        'last_activity' => now()->subMinutes((int) config('session.lifetime') + 1)->timestamp,
    ]);
    expect($updated)->toBe(1);

    $page->back()
        ->assertPathIs('/login')
        ->assertValue('input[name="email"]', '');
})->with(['light', 'dark']);

it('revalidates private history when Back is the first action after remote session revocation', function (string $appearance): void {
    useDatabaseSessionsForHistoryTest();
    $user = User::factory()->create(['locale' => 'en']);
    $page = leavePrivateProfileInHistory($user, $appearance);

    app(RevokeBrowserSessionsAction::class)->afterCredentialsChange($user);

    $page->back()
        ->assertPathIs('/login')
        ->assertValue('input[name="email"]', '');
})->with(['light', 'dark']);

it('clears private history when identity confirmation ends the browser session', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $page = visitPrivateProfileForHistoryTest($user)
        ->click('a[href="'.route('security.edit', absolute: false).'"]');
    $form = '[role="alertdialog"] form';
    $password = $form.' input[autocomplete="current-password"]';

    for ($failure = 1; $failure <= 5; $failure++) {
        $page->fill($password, 'incorrect')->click($form.' button[type="submit"]');

        if ($failure < 5) {
            $page->assertValue($password, '');
        }
    }

    $page->assertSee('Log in')
        ->assertPathIs('/login')
        ->back()
        ->assertPathIs('/login')
        ->assertValue('input[name="email"]', '');
});
