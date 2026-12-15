<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\User;
use App\Services\ActivityEventLoggerService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Support\WebAuthn;
use Qiick\McpOAuth\Contracts\ConsentStepUpContract;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

/** Binds verified Fortify factors to one OAuth action in the current browser session. */
final readonly class McpOAuthStepUpService implements ConsentStepUpContract
{
    private const int FRESH_SECONDS = 300;

    /** A staff impersonation provider must store the original actor under this session key. */
    private const string IMPERSONATOR_SESSION_KEY = 'impersonated_by';

    public function __construct(
        private GenerateVerificationOptions $passkeyOptions,
        private VerifyPasskey $passkeys,
        private TwoFactorAuthenticationProvider $totp,
        private ActivityEventLoggerService $audit,
    ) {}

    /** @return array<string, mixed> */
    public function begin(Request $request): array
    {
        $user = $this->browserUser($request);
        $purpose = $request->string('purpose')->toString();
        $target = $request->string('target')->toString();
        $this->authorizeTarget($request, $user, $purpose, $target);

        $methods = $this->methods($user);
        $method = $request->string('method')->toString();
        if ($method === '') {
            return ['methods' => array_values(array_filter($methods, fn (string $choice): bool => $choice !== 'passkey'
                || $request->boolean('can_use_passkey')))];
        }

        abort_unless(in_array($method, $methods, true), 403);
        $options = $method === 'passkey' ? ($this->passkeyOptions)($user) : null;
        $attempt = Str::random(64);
        Cache::put($this->cacheKey('attempt', $attempt), [
            'context' => $this->context($request, $user, $purpose, $target),
            'action' => $this->action($purpose, $target),
            'purpose' => $purpose,
            'adminTarget' => $purpose === 'mcp-oauth.approve' ? null : $target,
            'method' => $method,
            'options' => $options === null ? null : WebAuthn::toJson($options),
        ], self::FRESH_SECONDS);

        return ['attempt' => $attempt, ...($options === null ? [] : ['public_key' => WebAuthn::toBrowserArray($options)])];
    }

    /** @return array{method: string, expires_at: int, proof: string} */
    public function verify(Request $request): array
    {
        $user = $this->browserUser($request);
        $key = $this->cacheKey('attempt', $request->string('attempt')->toString());
        /** @var array{context: string, action: string, purpose: string, adminTarget: string|null, method: string, options: string|null}|null $attempt */
        $attempt = Cache::get($key);
        abort_unless($attempt !== null && hash_equals($attempt['context'], $this->generation($request, $user, $attempt['action'])), 423);
        if ($attempt['adminTarget'] !== null) {
            $this->authorizeTarget($request, $user, $attempt['purpose'], $attempt['adminTarget']);
        }
        abort_unless(in_array($attempt['method'], $this->methods($user), true) && Cache::add($key.':used', true, self::FRESH_SECONDS), 423);
        Cache::forget($key);

        $passkeyId = $this->verifyMethod($request, $user, $attempt['options']);
        $proof = Str::random(64);
        $expires = now()->addSeconds(self::FRESH_SECONDS);
        $this->audit->logDurably('mcp', 'oauth_step_up_confirmed', 'OAuth identity confirmed', $user, [
            'purpose' => $attempt['purpose'],
            'method' => $attempt['method'],
        ]);
        Cache::put($this->cacheKey('proof', $proof), [
            'context' => $attempt['context'],
            'method' => $attempt['method'],
            'passkey' => $passkeyId,
            'expires' => $expires->getTimestamp(),
        ], $expires);

        return ['method' => $attempt['method'], 'expires_at' => $expires->getTimestamp(), 'proof' => $proof];
    }

    public function ensureConfirmed(Request $request, Authenticatable $user, string $purpose, string $target): void
    {
        $actor = $this->browserUser($request);
        abort_unless($user instanceof User && $actor->is($user), 403);
        $proof = $request->header('X-Mcp-OAuth-Step-Up', '');
        abort_unless(strlen($proof) === 64, 423);
        $key = $this->cacheKey('proof', $proof);
        /** @var array{context: string, method: string, passkey: int|string|null, expires: int}|null $confirmation */
        $confirmation = Cache::get($key);
        abort_unless($confirmation !== null && $confirmation['expires'] > now()->timestamp
            && hash_equals($confirmation['context'], $this->context($request, $actor, $purpose, $target))
            && in_array($confirmation['method'], $this->methods($actor), true)
            && ($confirmation['passkey'] === null || $actor->passkeys()->useWritePdo()->whereKey($confirmation['passkey'])->exists())
            && Cache::add($key.':used', true, self::FRESH_SECONDS), 423);
        Cache::forget($key);
    }

    private function browserUser(Request $request): User
    {
        $user = $request->user();
        $authorization = $request->header('Authorization');
        abort_unless($user instanceof User && $request->hasSession()
            && ! $request->session()->has(self::IMPERSONATOR_SESSION_KEY)
            && ($authorization === null || preg_match('/^Basic [^ ,]+$/iD', $authorization) === 1), 403);

        $actor = User::query()->useWritePdo()->find($user->getKey());
        abort_unless($actor instanceof User && $actor->is_active, 403);

        return $actor;
    }

    private function authorizeTarget(Request $request, User $actor, string $purpose, string $target): void
    {
        if ($purpose === 'mcp-oauth.approve') {
            $pending = $request->session()->get('authToken');
            abort_unless(is_string($pending) && hash_equals($pending, $target), 423);

            return;
        }

        if ($purpose === 'sessions.admin-revoke') {
            abort_unless(Str::isUuid($target), 404);
            $user = User::query()->useWritePdo()->where('public_id', $target)->first();
            abort_unless($user !== null && $actor->can('revokeSessions', $user), 403);

            return;
        }

        [$organisation, $grantId] = array_pad(explode('/', $target, 2), 2, '');
        abort_unless(Str::isUuid($organisation) && Str::isUuid($grantId), 404);
        $grants = app(McpOAuthGrantService::class);
        abort_unless($grants->canManageOrganisation($actor, $organisation), 403);
        $grant = $grants->findInOrganisation($organisation, $grantId);
        abort_unless($grant !== null && ! $grant->isRevoked, 404);
        abort_if($grants->isProtectedUser($grant->userIdentifier), 403);
    }

    /** @return list<string> */
    private function methods(User $user): array
    {
        $methods = [];
        if (Features::canManagePasskeys() && $user->passkeys()->useWritePdo()->exists()) {
            $methods[] = 'passkey';
        }
        if (Features::canManageTwoFactorAuthentication() && $user->password !== null
            && $user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null) {
            $methods[] = 'password_and_totp';
        }

        return $methods;
    }

    private function verifyMethod(Request $request, User $user, ?string $options): int|string|null
    {
        if ($options === null) {
            if ($user->password === null || $user->two_factor_secret === null
                || ! Hash::check($request->string('password')->toString(), $user->password)
                || ! $this->totp->verify(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), $request->string('code')->toString())) {
                throw ValidationException::withMessages(['code' => __('The confirmation was invalid.')]);
            }

            return null;
        }

        try {
            $assertion = WebAuthn::fromJson(json_encode($request->input('assertion'), JSON_THROW_ON_ERROR), PublicKeyCredential::class);
        } catch (Throwable) {
            throw ValidationException::withMessages(['assertion' => __('The confirmation was invalid.')]);
        }
        $passkey = ($this->passkeys)($assertion, WebAuthn::fromJson($options, PublicKeyCredentialRequestOptions::class), $user);

        return $passkey->getKey();
    }

    private function context(Request $request, User $user, string $purpose, string $target): string
    {
        return $this->generation($request, $user, $this->action($purpose, $target));
    }

    private function generation(Request $request, User $user, string $action): string
    {
        return hash_hmac('sha256', serialize([
            $action, $request->session()->getId(), $user->getKey(), $user->password,
            $user->remember_token, $user->two_factor_secret,
            $user->two_factor_recovery_codes, $user->two_factor_confirmed_at?->timestamp,
        ]), (string) config('app.key'));
    }

    private function action(string $purpose, string $target): string
    {
        return hash('sha256', $purpose."\0".$target);
    }

    private function cacheKey(string $type, string $value): string
    {
        return 'mcp-oauth:step-up:'.$type.':'.hash('sha256', $value);
    }
}
