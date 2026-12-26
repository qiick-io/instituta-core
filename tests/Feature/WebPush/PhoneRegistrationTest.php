<?php

declare(strict_types=1);

use App\Actions\DeleteUserAction;
use App\Actions\RevokeBrowserSessionsAction;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Jobs\SendWebPushJob;
use App\Models\Activity;
use App\Models\User;
use App\Models\WebPushSubscription;
use App\Notifications\PhoneNotificationsChangedNotification;
use App\Services\PersonalDataExportService;
use App\Services\SettingsRepositoryService;
use App\Services\StepUp\InstitutaStepUpService;
use App\Services\WebPush\VapidKeyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Passkey;
use PragmaRX\Google2FA\Google2FA;

require_once __DIR__.'/../../Support/web-push-helpers.php';

/** A person registers a phone with step-up, and loses it with whatever protected the account. */
beforeEach(function (): void {
    configureWebPush();
    Queue::fake();
    Notification::fake();
    $this->withoutVite();
    $this->user = User::factory()->create();
});

it('registers a phone once the person confirmed with a strong method', function (): void {
    $this->actingAs($this->user)->post(route('phones.store'), phonePayload())->assertRedirect(route('profile.edit'));

    $phone = WebPushSubscription::query()->sole();
    expect($phone->user_id)->toBe($this->user->id)->and($phone->endpoint)->toBe(PHONE_ENDPOINT);
    $stored = json_encode(DB::table('web_push_subscriptions')->first(), JSON_THROW_ON_ERROR);
    expect($stored)->not->toContain('phone-1')->not->toContain(PHONE_PUBLIC_KEY)->not->toContain(PHONE_AUTH);
    Queue::assertPushed(SendWebPushJob::class, fn (SendWebPushJob $job): bool => $job->subscriptionId === $phone->id);
    Notification::assertSentTo($this->user, PhoneNotificationsChangedNotification::class, fn ($notice): bool => $notice->toArray($this->user)['type'] === 'phone_added');

    $this->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('phoneNotifications.phones.0.label', 'iPhone')->where('phoneNotifications.phones.0.isCurrent', true)
        ->missing('phoneNotifications.phones.0.endpoint'));
    expect(Activity::query()->where('event', 'web_push.registered')->sole()->toJson())
        ->toContain($phone->id)->not->toContain('phone-1')->not->toContain('iPhone');
});

it('refuses a registration without step-up, with a password alone and with a proof for another phone', function (): void {
    $this->withoutAutomaticIdentityConfirmation()->actingAs($this->user);
    $context = $this->postJson(route('phones.store'), phonePayload())->assertStatus(423)->json('context');
    $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])->assertForbidden();

    $proof = $this->identityProofWithAuthenticator($context, $this->user)['proof'];
    $this->postJson(route('phones.store'), phonePayload('https://fcm.googleapis.com/fcm/send/other'), [RequireIdentityConfirmationMiddleware::PROOF => $proof])
        ->assertStatus(423);
    expect(WebPushSubscription::query()->count())->toBe(0);
});

it('refuses API credentials on every phone route', function (): void {
    $phone = registeredPhone($this->user);
    foreach ([['post', route('phones.store')], ['post', route('phones.current')], ['post', route('phones.test', $phone->id)], ['delete', route('phones.destroy', $phone->id)]] as [$method, $url]) {
        $this->json($method, $url, phonePayload(), ['Authorization' => 'Bearer ins_test'])->assertUnauthorized();
    }
    $this->actingAs($this->user)->postJson(route('phones.store'), phonePayload(), ['Authorization' => 'Bearer ins_test'])->assertForbidden();
});

it('refuses an impersonated session', function (): void {
    $this->actingAs($this->user)->withSession([InstitutaStepUpService::IMPERSONATOR_SESSION_KEY => 1])
        ->postJson(route('phones.store'), phonePayload())->assertForbidden();
    expect(WebPushSubscription::query()->count())->toBe(0);
});

it('accepts only addresses of known push services', function (string $endpoint): void {
    $this->actingAs($this->user)->post(route('phones.store'), phonePayload($endpoint))->assertSessionHasErrors('endpoint');
    expect(WebPushSubscription::query()->count())->toBe(0);
})->with([
    'another host' => 'https://push.example/send/1',
    'a look-alike host' => 'https://fcm.googleapis.com.push.example/1',
    'a host ending alike' => 'https://evilfcm.googleapis.com/1',
    'plain HTTP' => 'http://fcm.googleapis.com/1',
    'another port' => 'https://fcm.googleapis.com:8443/1',
    'credentials' => 'https://fcm.googleapis.com@push.example/1',
    'an internal address' => 'https://169.254.169.254/latest',
]);

it('registers nothing when push is off or its keys cannot be read', function (bool $hasKeys): void {
    if ($hasKeys) {
        app(SettingsRepositoryService::class)->setMany([SettingsRepositoryService::PUSH_ENABLED => false]);
    } else {
        DB::table('settings')->where('key', VapidKeyService::SETTING_KEY)->update(['value' => json_encode('unreadable')]);
    }

    $this->actingAs($this->user)->post(route('phones.store'), phonePayload())->assertNotFound();
    $this->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('phoneNotifications.publicKey', null)->where('phoneNotifications.isConfigured', $hasKeys));
})->with(['off' => true, 'unreadable keys' => false]);

it('moves a browser to the account that registers it and tells the previous owner', function (): void {
    $previousOwner = User::factory()->create();
    $old = registeredPhone($previousOwner);

    $this->actingAs($this->user)->post(route('phones.store'), phonePayload())->assertRedirect();

    $phone = WebPushSubscription::query()->sole();
    expect($phone->user_id)->toBe($this->user->id)->and($phone->id)->not->toBe($old->id);
    Notification::assertSentTo($previousOwner, PhoneNotificationsChangedNotification::class, function ($notice) use ($previousOwner): bool {
        $text = json_encode([$notice->toArray($previousOwner), $notice->toMail($previousOwner)->toArray()], JSON_THROW_ON_ERROR);

        return $notice->toArray($previousOwner)['type'] === 'phone_taken_over'
            && ! str_contains($text, $this->user->email) && ! str_contains($text, $this->user->name);
    });
});

it('tells a browser only whether its own subscription is registered', function (): void {
    $someoneElse = registeredPhone(User::factory()->create(), 'https://fcm.googleapis.com/fcm/send/other');
    registeredPhone($this->user);
    $this->actingAs($this->user);

    $this->postJson(route('phones.current'), ['endpoint' => PHONE_ENDPOINT])->assertExactJson(['is_registered' => true]);
    $this->postJson(route('phones.current'), ['endpoint' => $someoneElse->endpoint])->assertExactJson(['is_registered' => false]);
    $this->postJson(route('phones.current'), ['endpoint' => PHONE_ENDPOINT.'-changed'])->assertExactJson(['is_registered' => false]);
    expect(WebPushSubscription::query()->count())->toBe(2);
});

it('removes and tests only a phone of the person', function (): void {
    $own = registeredPhone($this->user);
    $other = registeredPhone(User::factory()->create(), 'https://fcm.googleapis.com/fcm/send/other');
    $this->actingAs($this->user);

    $this->post(route('phones.test', $other->id))->assertNotFound();
    $this->delete(route('phones.destroy', $other->id))->assertNotFound();
    $this->post(route('phones.test', $own->id))->assertRedirect();
    Queue::assertPushed(SendWebPushJob::class, 1);
    $this->delete(route('phones.destroy', $own->id))->assertRedirect();
    expect(WebPushSubscription::query()->pluck('id')->all())->toBe([$other->id]);
});

it('ends only the phone that signs out', function (): void {
    registeredPhone($this->user);
    $kept = registeredPhone($this->user, 'https://fcm.googleapis.com/fcm/send/kept');
    $this->actingAs($this->user)->postJson(route('phones.current'), ['endpoint' => PHONE_ENDPOINT])->assertOk();

    $this->post(route('logout'))->assertRedirect();

    expect(WebPushSubscription::query()->pluck('id')->all())->toBe([$kept->id]);
});

it('ends every phone when what protected the account changes', function (Closure $change): void {
    registeredPhone($this->user);
    registeredPhone($this->user, 'https://fcm.googleapis.com/fcm/send/second');
    $other = registeredPhone(User::factory()->create(), 'https://fcm.googleapis.com/fcm/send/other');

    $change($this, $this->user);

    expect(WebPushSubscription::query()->pluck('id')->all())->toBe([$other->id]);
})->with([
    'sessions revoked' => [fn ($test, User $user) => app(RevokeBrowserSessionsAction::class)->execute($user, null, $user)],
    'password changed' => [fn ($test, User $user) => $test->actingAs($user)->put(route('user-password.update'), [
        'current_password' => 'password', 'password' => 'A-new-long-passphrase-42', 'password_confirmation' => 'A-new-long-passphrase-42',
    ])->assertSessionHasNoErrors()],
    'deactivated' => [fn ($test, User $user) => $user->update(['is_active' => false])],
    'erased' => [fn ($test, User $user) => app(DeleteUserAction::class)->execute($user)],
    'recovery code sign-in' => [function ($test, User $user): void {
        $user->forceFill(['two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        app(GenerateNewRecoveryCodes::class)($user);
        $test->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('two-factor.login'));
        $test->post(route('two-factor.login.store'), ['recovery_code' => $user->refresh()->recoveryCodes()[0]])->assertRedirect();
    }],
    'passkey removed' => [fn ($test, User $user) => event(new PasskeyDeleted($user, new Passkey))],
    'lost passkey replaced' => [function ($test, User $user): void {
        $request = Request::create(route('passkey.store'), 'POST', ['replace_lost_passkey' => true]);
        $request->setRouteResolver(static fn () => Route::getRoutes()->getByName('passkey.store'));
        app()->instance('request', $request);
        event(new PasskeyRegistered($user, new Passkey));
    }],
    'authenticator removed' => [fn ($test, User $user) => event(new TwoFactorAuthenticationDisabled($user))],
    'authenticator replaced' => [function ($test, User $user): void {
        $user->forceFill(['two_factor_secret' => 'old'])->save();
        $user->forceFill(['two_factor_secret' => 'new'])->save();
        event(new TwoFactorAuthenticationEnabled($user));
    }],
]);

it('ends a phone that was added between a recovery sign-in and the restored factor', function (): void {
    $this->freezeSecond();
    $this->user->forceFill(['two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
    app(GenerateNewRecoveryCodes::class)($this->user);
    $this->post(route('login.store'), ['email' => $this->user->email, 'password' => 'password']);
    $this->post(route('two-factor.login.store'), ['recovery_code' => $this->user->refresh()->recoveryCodes()[0]])->assertRedirect();
    registeredPhone($this->user);

    $secret = $this->postJson(route('identity-confirmation.begin-recovered-totp'))->assertOk()->json('secret_key');
    expect(WebPushSubscription::query()->count())->toBe(1);
    $this->postJson(route('identity-confirmation.complete-recovered-totp'), ['code' => (new Google2FA)->oathTotp($secret, intdiv(now()->getTimestamp(), 30))])->assertOk();

    expect(WebPushSubscription::query()->count())->toBe(0);
});

it('keeps the phones when a first passkey or authenticator is added', function (): void {
    registeredPhone($this->user);

    event(new PasskeyRegistered($this->user, new Passkey));
    $this->user->forceFill(['two_factor_secret' => 'first'])->save();
    event(new TwoFactorAuthenticationEnabled($this->user));

    expect(WebPushSubscription::query()->count())->toBe(1);
});

it('exports the name and dates of a phone and nothing that lets someone send to it', function (): void {
    registeredPhone($this->user);

    $rows = app(PersonalDataExportService::class)->export($this->user, 'cli')['packages']['instituta']['web_push_subscriptions']['rows'];

    expect($rows)->toHaveCount(1)->and(array_keys($rows[0]))->toBe(['label', 'created_at', 'last_success_at']);
});

it('serves a manifest with the name of the instance without signing in', function (): void {
    app(SettingsRepositoryService::class)->setMany(['app_name' => 'Acme Brain']);

    $this->get(route('web-app-manifest'))->assertOk()->assertHeader('Content-Type', 'application/manifest+json')
        ->assertJson(['name' => 'Acme Brain', 'display' => 'standalone', 'start_url' => '/']);
});
