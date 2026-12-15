<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Models\Organisation;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\Support\Header;
use Qiick\McpOAuth\Services\ConnectedAppsService;
use Qiick\McpOAuth\Services\PendingRevocationsService;

/**
 * Renders the user's OAuth grants in settings and preserves the package's JSON list contract.
 */
final class ConnectedAppsController
{
    public function __invoke(Request $request, ConnectedAppsService $connectedApps): JsonResponse|Response
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $isPageRequest = ! $request->wantsJson() && ($request->headers->has(Header::INERTIA)
            || in_array('text/html', $request->getAcceptableContentTypes(), true));
        $active = $connectedApps->forUser($user);
        if (! $isPageRequest && ! $request->boolean('include_revoked')) {
            return response()->json(['connectedApps' => $active], headers: ['Cache-Control' => 'no-store']);
        }

        $history = $connectedApps->historyForUser($user) ?? [];
        $grantIds = [
            ...array_column($active, 'id'),
            ...array_column($history, 'id'),
        ];
        $pendingIds = $grantIds === []
            ? []
            : PendingRevocationsService::query()->whereIn('grant_id', $grantIds)->pluck('grant_id')->all();
        $props = [
            'connectedApps' => $active,
            'revokedApps' => $history,
            'pendingGrantIds' => $pendingIds,
        ];

        if (! $isPageRequest) {
            return response()->json($props, headers: ['Cache-Control' => 'no-store']);
        }

        return Inertia::render('settings/connected-apps', [
            ...$props,
            'adminOrganisations' => $request->user()?->can('update', Setting::class)
                ? Organisation::query()->orderBy('name')->get(['id', 'name'])
                : [],
        ]);
    }
}
