<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ApiKeyEffectiveAccessService;
use App\Services\Mcp\McpOAuthConsentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Qiick\McpOAuth\Services\ConsentPreviewService;

/** Describes the proposed OAuth grant within the current Brain perimeter. */
final class PreviewMcpOAuthConsentController extends Controller
{
    public function __invoke(Request $request, ConsentPreviewService $preview, McpOAuthConsentService $consent, ApiKeyEffectiveAccessService $effectiveAccess): JsonResponse
    {
        $decision = $preview->decision($request);
        $user = $request->user();
        $perimeter = $user instanceof User ? $consent->currentPerimeter($request, $user) : null;
        abort_if($perimeter === null, 403);

        return response()->json(
            $effectiveAccess->preview($perimeter, $consent->credentialGrant($perimeter, $decision->scopes), $decision->scopes, isOAuthClient: true),
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }
}
