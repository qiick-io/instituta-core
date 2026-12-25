<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\WebPushSubscription;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/BrowserIdentityConfirmation.php';
require_once __DIR__.'/../Support/web-push-helpers.php';

/** A test browser has no push service, so its answers are replaced. The page, the worker and the server are real. */
function withPushService(mixed $page): mixed
{
    $page->script('() => {
        let subscription = null;
        window.Notification.requestPermission = async () => "granted";
        PushManager.prototype.getSubscription = async () => subscription;
        PushManager.prototype.subscribe = async () => (subscription = {
            endpoint: "'.PHONE_ENDPOINT.'",
            toJSON: () => ({ keys: { p256dh: "'.PHONE_PUBLIC_KEY.'", auth: "'.PHONE_AUTH.'" } }),
            unsubscribe: async () => { subscription = null; window.hasUnsubscribed = true; return true; },
        });
    }');

    return $page;
}

it('registers, tests and removes a phone', function (string $scheme): void {
    configureWebPush();
    Queue::fake();
    $user = User::factory()->create(['locale' => 'en']);
    $code = browserAuthenticatorCode($user);
    $this->actingAs($user);

    $pending = visit(route('profile.edit', absolute: false));
    $page = withPushService(($scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize(320, 800));
    $page->assertSee('Phone notifications')
        ->fill('#phone_label', 'My phone')
        ->click('[data-test="register-phone"]')
        ->waitForText('Confirm to get notifications on this phone.');
    confirmBrowserIdentityStrongly($page, $code);

    $page->waitForText('This device')->assertSee('My phone')->assertMissing('#phone_label')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        // The dialog closes with an animation.
        ->wait(0.5)
        ->assertNoAccessibilityIssues()
        ->screenshot(filename: 'phone-notifications-'.$scheme);
    expect(WebPushSubscription::query()->sole()->label)->toBe('My phone');

    $page->click('button[aria-label="Send a test to My phone"]')->waitForText('A test notification is on its way.')
        ->click('button[aria-label="Remove My phone"]')->waitForText('The phone no longer gets notifications.')
        ->assertVisible('#phone_label')
        ->assertScript('window.hasUnsubscribed === true')
        ->assertNoJavaScriptErrors();
    expect(WebPushSubscription::query()->count())->toBe(0);
})->with(['light', 'dark']);

it('forgets the subscription when the person closes the confirmation', function (): void {
    configureWebPush();
    $user = User::factory()->create(['locale' => 'en']);
    browserAuthenticatorCode($user);
    $this->actingAs($user);

    $page = withPushService(visit(route('profile.edit', absolute: false)));
    $page->click('[data-test="register-phone"]')->waitForText('Confirm to get notifications on this phone.')
        ->click('[role="alertdialog"] button:has-text("Cancel")')->wait(0.5)
        ->assertScript('window.hasUnsubscribed === true');
    expect(WebPushSubscription::query()->count())->toBe(0);
});

it('explains a refused permission without blaming the name', function (): void {
    configureWebPush();
    $this->actingAs(User::factory()->create(['locale' => 'en']));

    $page = visit(route('profile.edit', absolute: false));
    $page->script('() => { window.Notification.requestPermission = async () => "denied"; }');
    $page->click('[data-test="register-phone"]')
        ->waitForText('Your browser blocks notifications for Instituta.')
        ->assertAttribute('#phone_label', 'aria-describedby', 'phone-label-hint')
        ->assertMissing('#phone_label[aria-invalid]')
        ->assertNoAccessibilityIssues();
});

it('recognises the phone again after a new sign-in in the same window', function (): void {
    configureWebPush();
    $user = User::factory()->create(['locale' => 'en']);
    registeredPhone($user);
    $this->actingAs($user);

    $page = withPushService(visit(route('profile.edit', absolute: false)));
    $page->script('async () => { await navigator.serviceWorker.register("/sw.js"); const { pushManager } = await navigator.serviceWorker.ready; await pushManager.subscribe(); window.isSameWindow = true; }');
    $signOut = fn () => $page->click('[data-test="sidebar-menu-button"]')->click('[data-test="logout-button"]')->assertVisible('input[name="password"]');

    // The mocked browser appeared after the first check, so this session never learned which phone it is.
    $signOut();
    expect(WebPushSubscription::query()->count())->toBe(1);

    $page->fill('input[name="email"]', $user->email)->fill('input[name="password"]', 'password')->click('button[type="submit"]')
        ->assertVisible('[data-test="sidebar-menu-button"]')->assertScript('window.isSameWindow === true')->wait(1);
    $signOut();
    expect(WebPushSubscription::query()->count())->toBe(0);
});
