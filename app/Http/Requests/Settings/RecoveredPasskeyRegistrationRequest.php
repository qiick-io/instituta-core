<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Models\User;
use App\Services\StepUp\RecoveredFactorService;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Http\Requests\PasskeyRegistrationRequest;

/** Checks recovery eligibility before parsing a submitted WebAuthn credential. */
final class RecoveredPasskeyRegistrationRequest extends PasskeyRegistrationRequest
{
    public function authorize(): bool
    {
        $user = $this->user('web');

        return $user instanceof User && Features::canManagePasskeys()
            && app(RecoveredFactorService::class)->isEligible($this, $user);
    }
}
