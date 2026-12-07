<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Brain\PreviewApiKeyAccessRequest;
use App\Services\ApiKeyEffectiveAccessService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\JsonResponse;

/** Preview a Brain key for the current owner's permitted role and scope selection. */
final class PreviewApiKeyAccessController extends Controller
{
    public function __invoke(PreviewApiKeyAccessRequest $request, SessionPerimeterService $sessions, ApiKeyEffectiveAccessService $effectiveAccess): JsonResponse
    {
        $issuer = $sessions->requirePerimeter($request);
        /** @var list<string> $scopes */
        $scopes = $request->validated('scopes', []);

        return response()->json(
            $effectiveAccess->preview($issuer, $request->requestedGrant($issuer), $scopes),
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }
}
