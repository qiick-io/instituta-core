<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Actions\ForgetIdempotencyKeysAction;
use App\Actions\RevokeBrowserSessionsAction;
use App\Actions\RevokeMcpOAuthAfterAccountChangeAction;
use App\Models\User;
use App\Services\StepUp\SessionConfirmationRevocationService;
use App\Services\StepUp\SourceOnboardingConfirmationService;
use App\Services\StepUp\StepUpActionService;
use App\Services\StepUp\TwoFactorSetupConfirmationService;
use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\TwoFactorEnabledResponse;
use Laravel\Fortify\Fortify;
use Qiick\Access\Contracts\StepUpProductContract;
use Qiick\Access\Data\StepUpConfirmationData;
use Qiick\Access\StepUp\StepUpProtectionService;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/** Challenges browser writes, then consumes a proof around the existing route's mutation. */
final readonly class RequireIdentityConfirmationMiddleware
{
    use DetectsConcurrencyErrors;

    private const int CONSUME_ATTEMPTS = 3;

    public const string PROOF = 'X-Identity-Confirmation';

    public const string TYPED_NAME = 'X-Identity-Confirmation-Name';

    public const string NAME_SERVER_KEY = 'HTTP_X_IDENTITY_CONFIRMATION_NAME';

    public const string CONFIRMED_METHOD = 'identity_confirmation.verified_method';

    public const string APPROVED_ACTION = 'identity_confirmation.approved_action';

    public const string DOWNLOAD_CONTEXT = 'identity_confirmation.download_context';

    public const string DOWNLOAD_PROOF = 'identity_confirmation.download_proof';

    public function __construct(
        private StepUpProductContract $product,
        private StepUpActionService $actions,
        private StepUpProtectionService $protection,
        private SessionConfirmationRevocationService $revocations,
        private SourceOnboardingConfirmationService $onboarding,
        private TwoFactorSetupConfirmationService $twoFactorSetup,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        // Decisions on ordinary proposals share the route and keep their own checks.
        if ($request->routeIs('review.proposals.update') && $this->actions->nativeLesson($request) === null) {
            return $next($request);
        }

        $user = $request->user('web');
        if (! $user instanceof User || ! $this->product->allowsBrowserSession($request)
            || $request->bearerToken() !== null || $request->headers->has('X-Api-Key')) {
            $this->product->audit($request, 'protected.caller_denied', null);
            abort(403);
        }

        if ($this->twoFactorSetup->covers($request, $user)) {
            $response = DB::transaction(function () use ($request, $next, $user): ?Response {
                $this->revocations->lockAccount((string) $user->id);
                abort_unless($this->actions->hasLiveBrowserSession($request, $user), 403);

                $setup = $this->twoFactorSetup->coveredEnrollment($request, $user);
                if ($setup === null) {
                    return null;
                }

                $secret = $setup['secret'];
                if ($secret !== null && $request->routeIs('two-factor.qr-code', 'two-factor.secret-key')) {
                    $candidate = (clone $user)->forceFill(['two_factor_secret' => $secret]);

                    return response()->json($request->routeIs('two-factor.qr-code')
                        ? ['svg' => $candidate->twoFactorQrCodeSvg(), 'url' => $candidate->twoFactorQrCodeUrl()]
                        : ['secretKey' => Fortify::currentEncrypter()->decrypt($secret)])->header('Cache-Control', 'private, no-store');
                }

                return $next($request);
            });

            if ($response !== null) {
                if ($request->routeIs('two-factor.confirm') && $response->isRedirection()
                    && $request->session()->get('status') === Fortify::TWO_FACTOR_AUTHENTICATION_CONFIRMED
                    && ($response->exception ?? null) === null
                    && parse_url((string) $response->headers->get('Location'), PHP_URL_PATH) === route('security.edit', absolute: false)) {
                    RequireRecentIdentityMiddleware::continueCoveredSecurityVisit($request, $user);
                }

                return $response;
            }
        }

        if (! $this->actions->requiresProof($request, $user)) {
            if (! $this->onboarding->continues($request)) {
                return $next($request);
            }

            // A step covered by an earlier proof is fenced like one that carries a proof: the account
            // lock, then this browser's session row, so a revocation waits for it or it is refused.
            $response = DB::transaction(function () use ($request, $next, $user): ?Response {
                $this->revocations->lockAccount((string) $user->id);
                abort_unless($this->actions->hasLiveBrowserSession($request, $user), 403);

                // The cover is read again now that the lock is held: while this request waited, the
                // confirmation may have expired, the account's factors may have changed, or a
                // simultaneous request may have taken the single use. Then this one needs a proof.
                return $this->actions->requiresProof($request, $user) || ! $this->onboarding->claimBinding($request, $user)
                    ? null
                    : $next($request);
            });

            if ($response !== null) {
                $this->onboarding->publish($request, $user, $response, null);

                return $response;
            }
        }

        $typedName = $request->header(self::TYPED_NAME);
        if (is_string($typedName)) {
            $request->merge(['typed_name' => rawurldecode($typedName)]);
        }

        $isDownload = $request->routeIs(...StepUpActionService::DOWNLOADS);
        $proof = $request->header(self::PROOF);
        $downloadUrl = '/'.ltrim($request->getRequestUri(), '/');
        if ($isDownload && $proof === null && $request->session()->get(self::DOWNLOAD_PROOF.'.url') === $downloadUrl) {
            $proof = $request->session()->pull(self::DOWNLOAD_PROOF)['proof'];
        }
        if (is_string($proof) && preg_match('/\A[0-9a-f]{64}\z/D', $proof) === 1) {
            try {
                $confirmed = null;
                $enrollment = null;
                $isPasskeyRecovery = $request->routeIs('passkey.store') && $request->boolean('replace_lost_passkey');
                $apply = function (StepUpConfirmationData $confirmation) use ($request, $next, $user, $proof, $isPasskeyRecovery, &$confirmed, &$enrollment): Response {
                    $request->attributes->set(self::CONFIRMED_METHOD, $confirmation->method);
                    $request->attributes->set(self::APPROVED_ACTION, $request->route()?->getName());

                    $confirmed = $confirmation;
                    if ($isPasskeyRecovery) {
                        app(ForgetIdempotencyKeysAction::class)->forAccountRecovery($user, $user);
                    }
                    // A fresh proof alone cannot redisplay the seed of an active authenticator.
                    abort_if($request->routeIs('two-factor.qr-code', 'two-factor.secret-key') && $user->hasEnabledTwoFactorAuthentication(), 404);
                    $enrollment = $this->twoFactorSetup->prepareReplacement($request, $user);
                    $response = $enrollment === null ? $next($request) : app(TwoFactorEnabledResponse::class)->toResponse($request);
                    // Sessions and grants are already revoked when only the follow-up revocation is still pending.
                    $isPendingRevocation = $response->getStatusCode() === 409
                        && $request->routeIs('mcp-oauth.connected-apps.destroy', 'mcp-oauth.admin.grants.destroy', 'users.sessions.destroy');
                    // Inertia sends an external redirect, such as the return to an OAuth client, as 409 with a location.
                    $isExternalRedirect = $response->getStatusCode() === 409 && $response->headers->has('X-Inertia-Location');
                    if (! $isPendingRevocation && ! $isExternalRedirect && ($response->isClientError() || $response->isServerError() || ($response->exception ?? null) !== null)) {
                        throw new HttpResponseException($response);
                    }

                    if ($isPasskeyRecovery) {
                        app(RevokeBrowserSessionsAction::class)->afterCredentialsChange($user, $request->session()->getId());
                        $version = $user->browser_session_version;
                        $user->getConnection()->afterCommit(static function () use ($request, $user, $version): void {
                            $request->session()->put(EnsureActiveBrowserSessionMiddleware::VERSION, $version);
                            app(RevokeMcpOAuthAfterAccountChangeAction::class)->execute($user, RevocationReasonEnum::TwoFactorReset, actor: $user);
                        });
                    }

                    if ($request->routeIs('two-factor.enable') && ($response->isSuccessful() || $response->isRedirection())) {
                        $enrollment ??= $this->twoFactorSetup->pendingEnrollment($request, $user);
                    }

                    // A factor change invalidates existing confirmations. Let its Security visit finish.
                    if ($request->routeIs('user-password.update', 'two-factor.enable', 'two-factor.confirm', 'two-factor.disable', 'two-factor.regenerate-recovery-codes', 'passkey.destroy')
                        && $response->isRedirection()
                        && parse_url((string) $response->headers->get('Location'), PHP_URL_PATH) === route('security.edit', absolute: false)) {
                        RequireRecentIdentityMiddleware::continueSecurityVisit($request, $user, $proof);
                    }

                    return $response;
                };

                // Session revocations and TOTP replay claims must follow the proof write in the same transaction.
                // Take both account locks before the access mutex, as recovery also takes the account lock first.
                $target = $request->routeIs('users.update') ? $request->route('user') : null;
                $accountIds = $target instanceof User ? [(string) $user->id, (string) $target->id] : [];
                $response = $isPasskeyRecovery || $request->routeIs('sessions.destroy', 'sessions.destroy-others', 'users.sessions.destroy', 'users.update', 'user-password.update', 'two-factor.confirm')
                    ? $this->revocations->afterProof(fn (): Response => $this->protection->consume($request, $proof, $apply), $accountIds)
                    : $this->consume($request, $proof, $apply);
                // The proof is consumed and committed: only now may it cover the next step of its flow.
                $this->onboarding->publish($request, $user, $response, $confirmed);
                if ($enrollment !== null && $confirmed !== null) {
                    $this->twoFactorSetup->publish($request, $user, $confirmed, $enrollment);
                }

                return $response;
            } catch (Throwable $exception) {
                if ($exception instanceof HttpResponseException) {
                    return $exception->getResponse();
                }

                if (! $exception instanceof HttpException || $exception->getStatusCode() !== 423) {
                    throw $exception;
                }
            }
        }

        $action = $this->actions->resolve($request, $user, null);
        abort_if($action === null, 403);

        $context = $this->actions->remember($request, $user, $action);
        if ($isDownload && ! $request->expectsJson() && ! $request->headers->has('X-Inertia')) {
            $request->session()->put([
                'url.intended' => $downloadUrl,
                self::DOWNLOAD_CONTEXT => ['reference' => $context, 'purpose' => $action->purpose, 'url' => $downloadUrl],
            ]);

            return to_route('password.confirm')->header('Cache-Control', 'no-store');
        }

        return response()->json([
            'code' => 'identity_confirmation_required',
            'context' => $context,
            'purpose' => $action->purpose,
            'typed_name' => $action->typedName,
        ], 423)->header('Cache-Control', 'no-store');
    }

    /**
     * Confirming a decision set waits for other publications. One that commits meanwhile makes the
     * transaction start over. It rolled back with its proof, so running it again is safe.
     *
     * @param  Closure(StepUpConfirmationData): Response  $apply
     */
    private function consume(Request $request, #[\SensitiveParameter] string $proof, Closure $apply): Response
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->protection->consume($request, $proof, $apply);
            } catch (Throwable $exception) {
                $cause = $exception instanceof HttpResponseException ? $exception->getResponse()->exception ?? null : null;
                if ($attempt >= self::CONSUME_ATTEMPTS || ! $request->routeIs('review.decisions.confirm')
                    || ! $cause instanceof Throwable || ! $this->causedByConcurrencyError($cause)) {
                    throw $exception;
                }
            }
        }
    }
}
