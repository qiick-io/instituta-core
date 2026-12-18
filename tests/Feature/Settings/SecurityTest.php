<?php

declare(strict_types=1);

use App\Http\Middleware\RequireRecentIdentityMiddleware;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Features;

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

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertInertia(function (Assert $page) use ($user): void {
            app(EnableTwoFactorAuthentication::class)($user);
            // Enabling changes the account's factors: the interface finishes its Security visit.
            $this->withSession(['two_factor_confirming_at' => time() - 1, RequireRecentIdentityMiddleware::SECURITY_CONTINUATION => ['expires' => time() + 10, 'page' => true]]);

            $page->reloadOnly(['review', 'notifications'], fn (Assert $partial) => $partial
                ->has('review')
                ->has('notifications')
                ->missing('twoFactorEnabled'));

            expect($user->refresh()->two_factor_secret)->not->toBeNull();
        });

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
    $user = User::factory()->create();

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
