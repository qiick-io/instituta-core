<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Http\Controllers\PasskeyRegistrationController;
use Qiick\Access\Contracts\StepUpProductContract;

/** Starts a replacement ceremony. The verified registration still needs a single-use proof. */
final class PasskeyRecoveryOptionsController
{
    public function __invoke(Request $request, StepUpProductContract $product, GenerateRegistrationOptions $options, PasskeyRegistrationController $registration): JsonResponse
    {
        $user = $request->user('web');
        abort_unless($user instanceof User && $product->allowsBrowserSession($request)
            && ! $request->headers->has('Authorization') && ! $request->headers->has('X-Api-Key'), 403);
        $factors = $product->factors($request, $user);
        abort_unless($factors->passkeyIds !== [] && ($factors->hasRecoveryCode || $factors->issuer !== null), 403);

        return $registration->index($request, $options)->header('Cache-Control', 'no-store');
    }
}
