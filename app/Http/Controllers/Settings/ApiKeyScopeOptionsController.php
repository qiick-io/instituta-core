<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Brain\ApiKeyScopeRequest;
use App\Models\User;
use App\Services\BrainKeysService;
use Illuminate\Http\JsonResponse;

/** Grantable key settings are computed fresh for the selected scope. */
final class ApiKeyScopeOptionsController extends Controller
{
    public function __invoke(ApiKeyScopeRequest $request, BrainKeysService $keys): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return response()->json(
            $keys->creationOptions($user, $request->requireSelectedPerimeter()),
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }
}
