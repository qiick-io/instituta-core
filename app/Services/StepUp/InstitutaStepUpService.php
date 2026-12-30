<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Actions\ConsumeSavedRecoveryCodeAction;
use App\Models\User;
use App\Notifications\IdentityConfirmationEndedNotification;
use App\Services\ActivityEventLoggerService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Qiick\Access\Contracts\StepUpProductContract;
use Qiick\Access\Data\StepUpActionData;
use Qiick\Access\Data\StepUpFactorsData;
use Qiick\Access\Data\StepUpIdentityData;
use Qiick\Access\Enums\StepUpMethodEnum;

/** Connects Laravel Access to Instituta's live browser, factor and security-audit services. */
final readonly class InstitutaStepUpService implements StepUpProductContract
{
    /** A staff impersonation provider must store the original actor under this session key. */
    public const string IMPERSONATOR_SESSION_KEY = 'impersonated_by';

    public function __construct(
        private StepUpActionService $actions,
        private StepUpFactorsService $factors,
        private ConsumeSavedRecoveryCodeAction $recovery,
        private ActivityEventLoggerService $audit,
    ) {}

    public function allowsBrowserSession(Request $request): bool
    {
        $user = $request->user('web');

        // Only token callers are refused: HTTP Basic belongs to a reverse proxy in front of the app.
        return $request->hasSession() && ! $request->session()->has(self::IMPERSONATOR_SESSION_KEY)
            && $request->bearerToken() === null && ! $request->headers->has('X-Api-Key')
            && $user instanceof User && $user->is_active;
    }

    public function action(Request $request, Authenticatable $user, ?string $reference): ?StepUpActionData
    {
        return $user instanceof User ? $this->actions->resolve($request, $user, $reference) : null;
    }

    public function factors(Request $request, Authenticatable $user): StepUpFactorsData
    {
        abort_unless($user instanceof User, 403);

        return $this->factors->read($request, $user);
    }

    public function verifiesPassword(Authenticatable $user, #[\SensitiveParameter] string $password): bool
    {
        return $user instanceof User && $user->password !== null && Hash::check($password, $user->password);
    }

    public function totpReplayUntil(Authenticatable $user, #[\SensitiveParameter] string $code): ?int
    {
        return $user instanceof User ? $this->factors->totpReplayUntil($user, $code) : null;
    }

    /** @return array<string, mixed> */
    public function passkeyOptions(Authenticatable $user): array
    {
        abort_unless($user instanceof User, 403);

        return $this->factors->options($user);
    }

    /**
     * @param  array<array-key, mixed>  $assertion
     * @param  array<string, mixed>  $options
     */
    public function verifiesPasskey(Authenticatable $user, #[\SensitiveParameter] array $assertion, array $options): bool
    {
        return $user instanceof User && $this->factors->verifyPasskey($user, $assertion, $options);
    }

    public function consumeRecoveryCode(Authenticatable $user, #[\SensitiveParameter] string $code): bool
    {
        return $user instanceof User && $this->recovery->execute($user, $code);
    }

    /**
     * Instituta has no linked identity provider, so the factor inventory never offers this method.
     *
     * @param  array{prompt: string, max_age: int, state: string, nonce: string, code_challenge: string, code_challenge_method: string}  $parameters
     */
    public function identityProviderUrl(string $issuer, string $redirectUri, array $parameters): string
    {
        abort(404);
    }

    public function identityProviderClaims(string $issuer, string $redirectUri, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier): ?StepUpIdentityData
    {
        return null;
    }

    public function acceptsIdentityAssurance(StepUpActionData $action, StepUpIdentityData $identity): bool
    {
        return false;
    }

    public function audit(Request $request, string $event, ?StepUpMethodEnum $method, ?bool $isBackupEligible = null, ?bool $isBackedUp = null): void
    {
        $subject = $request->user('web');
        $impersonator = $request->hasSession() ? $request->session()->get(self::IMPERSONATOR_SESSION_KEY) : null;
        $actor = is_int($impersonator) || is_string($impersonator) ? User::query()->find($impersonator) : $subject;

        $this->audit->log('auth', 'identity_confirmation', 'Identity confirmation', $subject instanceof User ? $subject : null, $actor instanceof User ? $actor : null, [
            'outcome' => $event,
            'method' => $method?->value,
            'purpose' => $request->route()?->getName(),
            'request_id' => $request->header('X-Request-Id'),
            'is_backup_eligible' => $isBackupEligible,
            'is_backed_up' => $isBackedUp,
        ]);
    }

    public function notifySessionTerminated(Authenticatable $user): void
    {
        // The verifier invalidated the session before invoking this hook.
        Inertia::clearHistory();

        if ($user instanceof User) {
            try {
                $user->notify(new IdentityConfirmationEndedNotification);
            } catch (\Exception) {
                Log::notice('Identity confirmation notification could not be sent.', ['user_public_id' => $user->public_id]);
            }
        }
    }
}
