<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\FailedPasswordConfirmationResponse;
use Laravel\Fortify\Contracts\PasswordConfirmedResponse;
use Laravel\Passkeys\Contracts\PasskeyConfirmationResponse;
use Qiick\Access\StepUp\StepUpService;
use Symfony\Component\HttpFoundation\Response;

/** Keeps Fortify's legacy confirmation routes on the shared verifier and failure budget. */
final readonly class ConfirmLegacyIdentityMiddleware
{
    private const string PASSKEY_ATTEMPT = 'identity_confirmation.legacy_passkey';

    public function __construct(private StepUpService $stepUp) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('passkey.confirm')) {
            $request->replace([
                'attempt' => $request->session()->pull(self::PASSKEY_ATTEMPT),
                'assertion' => $request->input('credential'),
            ]);

            return $this->stepUp->verify($request)->status === 200
                ? app(PasskeyConfirmationResponse::class)->toResponse($request)
                : response()->json(['message' => __('Could not confirm your identity.')], 422);
        }

        $isPasskey = $request->routeIs('passkey.confirm-options');
        $password = $request->input('password');
        $request->replace(['context' => 'recent', 'method' => $isPasskey ? 'passkey' : 'password']);
        $attempt = $this->stepUp->begin($request);

        if ($attempt->status !== 200) {
            return $isPasskey
                ? response()->json($attempt->body, $attempt->status)
                : app(FailedPasswordConfirmationResponse::class)->toResponse($request);
        }

        if ($isPasskey) {
            $request->session()->put(self::PASSKEY_ATTEMPT, $attempt->body['attempt']);

            return response()->json(['options' => $attempt->body['public_key']])->header('Cache-Control', 'no-store');
        }

        $request->replace(['attempt' => $attempt->body['attempt'], 'password' => $password]);

        return $this->stepUp->verify($request)->status === 200
            ? app(PasswordConfirmedResponse::class)->toResponse($request)
            : app(FailedPasswordConfirmationResponse::class)->toResponse($request);
    }
}
