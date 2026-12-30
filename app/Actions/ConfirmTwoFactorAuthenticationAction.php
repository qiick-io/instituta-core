<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\WebPushEndReasonEnum;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\StepUp\TwoFactorSetupConfirmationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\StepUp\StepUpService;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/**
 * Fortify verifies the code against the instance the request loaded and saves that instance. An
 * enrollment replaced or cleared since then would be confirmed with a secret the account no
 * longer has: the row is locked and reloaded first.
 */
final class ConfirmTwoFactorAuthenticationAction extends ConfirmTwoFactorAuthentication
{
    /**
     * @param  mixed  $user
     * @param  string  $code
     */
    public function __invoke($user, $code): void
    {
        DB::transaction(function () use ($user, $code): void {
            if ($user instanceof User) {
                // A locking read returns the committed row. A plain one may answer from the snapshot an earlier
                // read of this transaction fixed, and that is where the proof's factor check runs.
                $user->refreshForUpdate();
            }

            if ($user instanceof User && $user->hasEnabledTwoFactorAuthentication() && request()->routeIs('two-factor.confirm')) {
                $this->confirmReplacement($user, $code);
            } else {
                parent::__invoke($user, $code);
            }

            if ($user instanceof User) {
                $userId = (string) $user->id;
                // Step-up takes its state lock before the user row lock.
                DB::afterCommit(static fn () => app(StepUpService::class)->resetAuthenticator($userId, StepUpMethodEnum::Totp));
            }
        });
    }

    private function confirmReplacement(User $user, #[\SensitiveParameter] mixed $code): void
    {
        $secret = app(TwoFactorSetupConfirmationService::class)->replacementSecret(request(), $user);
        if ($secret === null) {
            throw ValidationException::withMessages(['code' => __('Start authenticator replacement again.')])
                ->errorBag('confirmTwoFactorAuthentication');
        }

        // Fortify verifies the pending seed before it saves any changes.
        $candidate = (clone $user)->forceFill(['two_factor_secret' => $secret]);
        parent::__invoke($candidate, $code);
        app(GenerateNewRecoveryCodes::class)($candidate);
        app(EndWebPushSubscriptionsAction::class)->execute($candidate, WebPushEndReasonEnum::FactorReset);
        app(ActivityEventLoggerService::class)->twoFactorEnabled($candidate);
        $user->setRawAttributes($candidate->getAttributes(), sync: true);

        DB::afterCommit(fn () => app(RevokeMcpOAuthAfterAccountChangeAction::class)->execute($user, RevocationReasonEnum::TwoFactorReset));
    }
}
