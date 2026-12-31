<?php

declare(strict_types=1);

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Notifications\AccountConfirmationChangedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;

it('security page is displayed', function (): void {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);
    Features::passkeys([
        'confirmPassword' => true,
    ]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/security')
            ->where('canManagePasskeys', true)
            ->where('passkeys', [])
            ->where('canManageTwoFactor', true)
            ->where('twoFactorEnabled', false),
        );
});

it('security page requires a recent identity confirmation', function (): void {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    $user = User::factory()->create();

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $response = $this->withoutAutomaticIdentityConfirmation()->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'));

    // Laravel's password timestamp alone no longer opens the page.
    $response->assertRedirect(route('password.confirm'));
});

it('preserves pending two-factor enrollment during deferred sidebar reloads', function (): void {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
    Features::twoFactorAuthentication(['confirm' => true, 'confirmPassword' => true]);
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('security.edit'))->assertOk();
    app(EnableTwoFactorAuthentication::class)($user);
    $this->withSession(['two_factor_confirming_at' => time() - 1]);

    // The deferred request of the page, as Inertia sends it.
    $this->get(route('security.edit'), [
        'X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'settings/security', 'X-Inertia-Partial-Data' => 'review,notifications',
    ])->assertOk()->assertJsonStructure(['props' => ['review', 'notifications']])->assertJsonMissingPath('props.twoFactorEnabled');
    expect($user->refresh()->two_factor_secret)->not->toBeNull();

    $this->get(route('security.edit'))->assertOk();
    expect($user->refresh()->two_factor_secret)->toBeNull();
});

it('security page renders without two factor when feature is disabled', function (): void {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    config(['fortify.features' => []]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/security')
            ->where('canManagePasskeys', false)
            ->where('passkeys', [])
            ->where('canManageTwoFactor', false)
            ->missing('twoFactorEnabled')
            ->missing('requiresConfirmation'),
        );
});

it('password can be updated', function (): void {
    Notification::fake();
    config(['session.driver' => 'database']);
    $user = User::factory()->create(['remember_token' => 'old-remember-token']);
    DB::table('sessions')->insert([
        'id' => 'other-browser', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time(),
    ]);

    $response = $this
        ->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'new-password-phrase',
            'password_confirmation' => 'new-password-phrase',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('security.edit'));

    $this->assertTrue(Hash::check('new-password-phrase', $user->refresh()->password));
    $this->assertDatabaseMissing('sessions', ['id' => 'other-browser']);
    expect($user->remember_token)->not->toBe('old-remember-token');
    Notification::assertSentOnDemand(AccountConfirmationChangedNotification::class,
        static fn ($notification, $channels, $notifiable): bool => $notifiable->routes['mail'] === $user->email);
    $this->get(route('profile.edit'))->assertOk();
});

it('correct password must be provided to update password', function (): void {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'new-password-phrase',
            'password_confirmation' => 'new-password-phrase',
        ]);

    $response
        ->assertSessionHasErrors('current_password')
        ->assertRedirect(route('security.edit'));
});

it('rejects a malformed current password before changing it', function (mixed $password): void {
    $user = User::factory()->create();

    $this->actingAs($user)->putJson(route('user-password.update'), [
        'current_password' => $password,
        'password' => 'new-password-phrase',
        'password_confirmation' => 'new-password-phrase',
    ])->assertUnprocessable()->assertJsonValidationErrors('current_password');

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue();
})->with(['whitespace' => ['   '], 'array' => [['password']]]);

it('keeps the saved recovery codes and connected apps of a passkey holder when Security is read', function (): void {
    $user = User::factory()->create();
    $user->passkeys()->create(['name' => 'Work', 'credential_id' => 'work-passkey', 'credential' => []]);
    app(GenerateNewRecoveryCodes::class)($user);
    $codes = $user->fresh()->recoveryCodes();
    Event::fake([TwoFactorAuthenticationDisabled::class]);
    $this->actingAs($user);

    $this->get(route('security.edit'))->assertOk();
    $this->travel(2)->seconds();
    $this->get(route('security.edit'))->assertOk();

    Event::assertNotDispatched(TwoFactorAuthenticationDisabled::class);
    expect($user->fresh()->recoveryCodes())->toBe($codes);
});

it('clears only an abandoned, unconfirmed authenticator secret when Security is opened again', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    // The first read with a pending secret keeps it.
    app(EnableTwoFactorAuthentication::class)($user);
    Event::fake([TwoFactorAuthenticationDisabled::class]);
    $this->get(route('security.edit'))->assertOk();
    expect($user->fresh()->two_factor_secret)->not->toBeNull();

    // A later visit finds the enrollment unfinished.
    $this->travel(2)->seconds();
    $this->get(route('security.edit'))->assertOk();
    expect($user->fresh()->two_factor_secret)->toBeNull()->and($user->fresh()->two_factor_recovery_codes)->toBeNull();
    Event::assertNotDispatched(TwoFactorAuthenticationDisabled::class);
});

it('does not confirm an authenticator code against an enrollment the account no longer has', function (): void {
    $user = User::factory()->create();
    app(EnableTwoFactorAuthentication::class)($user);
    $loaded = User::query()->findOrFail($user->id);
    $code = (new Google2FA)->getCurrentOtp(Fortify::currentEncrypter()->decrypt($loaded->two_factor_secret));

    // Another request cleared the enrollment after this one loaded the account.
    User::query()->whereKey($user->id)->update(['two_factor_secret' => null, 'two_factor_recovery_codes' => null]);

    expect(fn () => app(ConfirmTwoFactorAuthentication::class)($loaded, $code))->toThrow(ValidationException::class)
        ->and($user->fresh()->two_factor_confirmed_at)->toBeNull();
});

it('does not clear an authenticator that was confirmed or replaced after the page request loaded the account', function (string $change): void {
    $user = User::factory()->create();
    app(EnableTwoFactorAuthentication::class)($user);
    // The instance the request works with keeps the pending enrollment it loaded.
    $this->actingAs(User::query()->findOrFail($user->id));
    $this->get(route('security.edit'))->assertOk();

    $replacement = Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP');
    User::query()->whereKey($user->id)->update($change === 'confirmed'
        ? ['two_factor_confirmed_at' => now()]
        : ['two_factor_secret' => $replacement, 'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['replacement-code']))]);

    $this->travel(2)->seconds();
    $this->get(route('security.edit'))->assertOk();

    $stored = DB::table('users')->where('id', $user->id)->first();
    expect($stored->two_factor_secret)->not->toBeNull()
        ->and($change === 'confirmed' ? $stored->two_factor_confirmed_at : $stored->two_factor_recovery_codes)->not->toBeNull();
})->with(['confirmed', 'replaced']);
