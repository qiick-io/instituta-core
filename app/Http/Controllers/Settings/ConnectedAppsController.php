<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\Support\Header;
use Qiick\McpOAuth\Services\ConnectedAppsService;

/**
 * Renders the user's OAuth grants in settings and preserves the package's JSON list contract.
 */
final class ConnectedAppsController
{
    public function __invoke(Request $request, ConnectedAppsService $connectedApps): JsonResponse|Response
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $props = ['connectedApps' => $connectedApps->forUser($user)];
        $isPageRequest = $request->headers->has(Header::INERTIA)
            || in_array('text/html', $request->getAcceptableContentTypes(), true);

        return $isPageRequest && ! $request->wantsJson()
            ? Inertia::render('settings/connected-apps', $props)
            : response()->json($props);
    }
}
