<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Fortify;
use PHPUnit\Framework\ExpectationFailedException;
use PragmaRX\Google2FA\Google2FA;

/**
 * Answers identity confirmation challenges with the factory password, for tests whose subject is
 * the operation behind the challenge. Tests of the confirmation itself switch it off.
 */
trait ConfirmsIdentityTrait
{
    private bool $confirmsIdentity = true;

    private bool $isConfirmingIdentity = false;

    public function withoutAutomaticIdentityConfirmation(bool $isDisabled = true): static
    {
        $this->confirmsIdentity = ! $isDisabled;

        return $this;
    }

    /** A browser sign-in also leaves the guard's key in the session and a session cookie. */
    public function actingAs(Authenticatable $user, $guard = null)
    {
        parent::actingAs($user, $guard);

        if ($user instanceof User && in_array($guard, [null, 'web'], true)) {
            $session = $this->app['session']->driver();
            $key = Auth::guard('web')->getName();
            // Signing in as someone else starts a new session, as a real sign-in does.
            if ($session->has($key) && (string) $session->get($key) !== (string) $user->id) {
                $session->setId(null);
            }

            $this->withSession([$key => $user->id])
                ->withCredentials()->withCookie(config()->string('session.cookie'), $session->getId());

            // With the database driver a signed-in browser has a session row: its sign-in request wrote it.
            if ($session->getHandler() instanceof DatabaseSessionHandler) {
                $session->save();
            }
        }

        return $this;
    }

    public function signInForConfirmation(User $user): static
    {
        return $this->actingAs($user, 'web');
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array<string, mixed>
     */
    public function identityProof(string $context, string $method = 'password', array $credentials = ['password' => 'password']): array
    {
        $wasConfirming = $this->isConfirmingIdentity;
        $this->isConfirmingIdentity = true;

        try {
            $attempt = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => $method])
                ->assertOk()->json('attempt');

            return $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, ...$credentials])->assertOk()->json();
        } finally {
            $this->isConfirmingIdentity = $wasConfirming;
        }
    }

    /**
     * Confirms with the password and a live authenticator code. The account gets a fresh secret,
     * so an earlier code of the same test is never refused as a replay.
     *
     * @return array<string, mixed>
     */
    public function identityProofWithAuthenticator(string $context, User $user, ?string $typedName = null): array
    {
        $secret = (new Google2FA)->generateSecretKey();
        $user->forceFill([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $this->identityProof($context, 'password_and_totp', [
            'password' => 'password',
            'code' => (new Google2FA)->oathTotp($secret, intdiv(now()->getTimestamp(), 30)),
            'typed_name' => $typedName,
        ]);
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        $context = $this->challengedContext($response);
        $user = Auth::guard('web')->user();

        if ($context === null || ! $user instanceof User) {
            return $response;
        }

        $this->isConfirmingIdentity = true;

        try {
            $this->signInForConfirmation($user);
            $json = ['context' => $context, 'method' => 'password'];
            $begun = $this->postJson(route('access.step-up.begin'), $json);
            $typedName = $response->baseResponse->getStatusCode() === 423 ? $response->json('typed_name') : null;
            $verified = $begun->status() === 200 ? $this->postJson(route('access.step-up.verify'), [
                'attempt' => $begun->json('attempt'), 'password' => 'password', 'typed_name' => $typedName,
            ]) : null;

            // A reusable confirmation returns no proof: the retried request passes on the confirmation itself.
            $proof = $verified?->status() === 200 ? ($verified->json('proof') ?? '') : null;

            // An action that refuses the password alone is confirmed with an authenticator code as well.
            if ($begun->status() === 403) {
                try {
                    $proof = $this->identityProofWithAuthenticator($context, $user, $typedName)['proof'] ?? null;
                } catch (ExpectationFailedException) {
                    $proof = null;
                } finally {
                    $this->isConfirmingIdentity = true;
                }
            }

            if (! is_string($proof)) {
                return $response;
            }

            $server['HTTP_X_IDENTITY_CONFIRMATION'] = $proof;
            if (is_string($typedName)) {
                $server[RequireIdentityConfirmationMiddleware::NAME_SERVER_KEY] = rawurlencode($typedName);
            }
            // Requests that carry no cookies of their own pick up the test browser's session cookie.
            $retryCookies = $cookies === [] ? $this->prepareCookiesForRequest() : $cookies;

            return parent::call($method, $uri, $parameters, $retryCookies, $files, $server, $content);
        } finally {
            $this->isConfirmingIdentity = false;
        }
    }

    private function challengedContext(TestResponse $response): ?string
    {
        if (! $this->confirmsIdentity || $this->isConfirmingIdentity) {
            return null;
        }

        $status = $response->baseResponse->getStatusCode();
        if ($status === 302 && $response->headers->get('Location') === route('password.confirm')) {
            return session()->get(RequireIdentityConfirmationMiddleware::DOWNLOAD_CONTEXT.'.reference', 'recent');
        }

        $body = $status === 423 ? $response->json() : null;

        return is_array($body) && ($body['code'] ?? null) === 'identity_confirmation_required' ? $body['context'] : null;
    }
}
