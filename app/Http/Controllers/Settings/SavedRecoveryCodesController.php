<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Http\Controllers\RecoveryCodeController;

/** Makes the same protected saved codes available to an account with passkeys alone. */
final class SavedRecoveryCodesController extends RecoveryCodeController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user('web');
        abort_unless($user instanceof User, 403);

        return response()->json($user->recoveryCodes())->header('Cache-Control', 'no-store');
    }
}
