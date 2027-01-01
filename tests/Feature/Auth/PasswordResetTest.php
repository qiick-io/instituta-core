<?php

declare(strict_types=1);

use App\Models\User;
use App\Notifications\AccountConfirmationChangedNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Laravel\Fortify\Features;

beforeEach(function (): void {

    $this->skipUnlessFortifyHas(Features::resetPasswords());
});

it('reset password link screen can be rendered', function (): void {
    $response = $this->get(route('password.request'));

    $response->assertOk();
});

it('reset password link can be requested', function (): void {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class);
});

it('reset password screen can be rendered', function (): void {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
        $response = $this->get(route('password.reset', $notification->token));

        $response->assertOk();

        return true;
    });
});

it('password can be reset with valid token', function (): void {
    Notification::fake();

    config(['session.driver' => 'database']);
    $user = User::factory()->create(['remember_token' => 'old-remember-token']);
    DB::table('sessions')->insert([
        'id' => 'reset-browser', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time(),
    ]);

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $response = $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        $this->assertDatabaseMissing('sessions', ['id' => 'reset-browser']);
        expect($user->refresh()->remember_token)->not->toBe('old-remember-token');

        return true;
    });
    Notification::assertSentOnDemand(AccountConfirmationChangedNotification::class,
        static fn ($notification, $channels, $notifiable): bool => $notifiable->routes['mail'] === $user->email);
});

it('password cannot be reset with invalid token', function (): void {
    $user = User::factory()->create();

    $response = $this->post(route('password.update'), [
        'token' => 'invalid-token',
        'email' => $user->email,
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ]);

    $response->assertSessionHasErrors('email');
});

it('answers a reset request the same way for known, unknown and repeated emails', function (): void {
    Notification::fake();
    $user = User::factory()->create();
    $answer = 'If an account exists for this address, we have emailed a password reset link.';

    foreach ([$user->email, 'nobody@example.test', $user->email] as $email) {
        $this->from(route('password.request'))->post(route('password.email'), ['email' => $email])
            ->assertRedirect(route('password.request'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', $answer);
        $this->postJson(route('password.email'), ['email' => $email])->assertOk()->assertExactJson(['message' => $answer]);
    }

    Notification::assertSentToTimes($user, ResetPassword::class, 1);
});

it('limits reset requests per client address without a different answer', function (bool $isJson): void {
    Notification::fake();
    $user = User::factory()->create();
    $request = fn (string $email) => $isJson
        ? $this->postJson(route('password.email'), ['email' => $email])
        : $this->from(route('password.request'))->post(route('password.email'), ['email' => $email]);

    foreach (range(1, 5) as $number) {
        $allowed = $request("nobody{$number}@example.test");
    }

    $allowed->assertHeaderMissing('Retry-After');
    $allowedStatus = session('status');

    foreach ([$user->email, 'nobody6@example.test'] as $email) {
        session()->forget('status');
        $refused = $request($email)->assertHeader('Retry-After');

        expect($refused->status())->toBe($allowed->status())
            ->and($refused->getContent())->toBe($allowed->getContent())
            ->and(session('status'))->toBe($allowedStatus)
            ->and(session('errors'))->toBeNull();
    }

    Notification::assertNothingSent();
    $this->assertDatabaseEmpty('password_reset_tokens');

    // Another client address has its own limit.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    $request($user->email)->assertHeaderMissing('Retry-After');
    Notification::assertSentToTimes($user, ResetPassword::class, 1);
})->with(['form' => false, 'JSON' => true]);

it('sends the reset mail only after the response', function (): void {
    Notification::fake();
    $user = User::factory()->create();

    $user->sendPasswordResetNotification('token');
    Notification::assertNothingSent();

    app(DeferredCallbackCollection::class)->invoke();
    Notification::assertSentToTimes($user, ResetPassword::class, 1);
});

it('refuses an invalid token the same way for known and unknown emails', function (): void {
    foreach ([User::factory()->create()->email, 'nobody@example.test'] as $email) {
        $this->post(route('password.update'), [
            'token' => 'invalid-token',
            'email' => $email,
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])->assertSessionHasErrors(['email' => __('passwords.token')]);
    }
});

it('answers the second of two simultaneous reset requests like any other', function (bool $isJson): void {
    Notification::fake();
    Exceptions::fake();
    $user = User::factory()->create();
    $request = fn (string $email) => $isJson
        ? $this->postJson(route('password.email'), ['email' => $email])
        : $this->from(route('password.request'))->post(route('password.email'), ['email' => $email]);

    $unknown = $request('nobody@example.test');
    $unknownStatus = session('status');
    session()->forget('status');

    // The first request stores its token between this one's delete and insert.
    DB::listen(function (QueryExecuted $query) use ($user): void {
        if (str_starts_with($query->sql, 'delete from') && str_contains($query->sql, 'password_reset_tokens')) {
            DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => 'first', 'created_at' => now()]);
        }
    });
    $second = $request($user->email);

    expect($second->status())->toBe($unknown->status())
        ->and($second->getContent())->toBe($unknown->getContent())
        ->and(session('status'))->toBe($unknownStatus)
        ->and(session('errors'))->toBeNull();
    Notification::assertNotSentTo($user, ResetPassword::class);
    Exceptions::assertNothingReported();
})->with(['form' => false, 'JSON' => true]);

it('requires email verification before issuing or accepting a reset', function (bool $hasChangedAddress): void {
    Notification::fake();
    $user = $hasChangedAddress ? User::factory()->create() : User::factory()->unverified()->create();
    $oldVerification = clone $user;
    if ($hasChangedAddress) {
        $user->update(['email' => 'changed@example.test']);
    }
    $originalPassword = $user->password;

    $unknown = $this->postJson(route('password.email'), ['email' => 'unknown@example.test']);
    $pending = $this->postJson(route('password.email'), ['email' => $user->email]);
    $pending->assertStatus($unknown->status())->assertExactJson($unknown->json());
    Notification::assertNotSentTo($user, ResetPassword::class);
    $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);

    $submit = fn (string $resetToken) => $this->post(route('password.update'), [
        'email' => $user->email, 'token' => $resetToken,
        'password' => 'correct-horse-battery', 'password_confirmation' => 'correct-horse-battery',
    ]);
    $submit(Password::createToken($user))->assertSessionHasErrors(['email' => __('passwords.token')]);
    if ($hasChangedAddress) {
        expect($oldVerification->markEmailAsVerified())->toBeFalse();
    }
    expect($user->fresh()->password)->toBe($originalPassword);

    $this->actingAs($user)->get(URL::temporarySignedRoute('verification.verify', now()->addMinute(), [
        'id' => $user->id, 'hash' => sha1($user->email),
    ]))->assertRedirect();
    expect($user->refresh()->hasVerifiedEmail())->toBeTrue();
    auth()->logout();
    Password::deleteToken($user);

    $this->postJson(route('password.email'), ['email' => $user->email])->assertStatus($unknown->status());
    app(DeferredCallbackCollection::class)->invoke();
    $notification = Notification::sent($user, ResetPassword::class)->sole();
    $submit($notification->token)->assertSessionHasNoErrors();
    expect($user->fresh()->password)->not->toBe($originalPassword);
})->with(['changed address' => true, 'initial unverified address' => false]);
