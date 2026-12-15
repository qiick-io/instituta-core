<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\RevokeBrowserSessionAction;
use App\Actions\RevokeBrowserSessionsAction;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\BrowserSessionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → Sessions: the user's signed-in browsers, with sign-out per browser and
 * for all other browsers.
 */
final class BrowserSessionController extends Controller
{
    public function index(Request $request, BrowserSessionService $browserSessionService): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('settings/sessions', [
            'sessions' => $browserSessionService->sessionsFor($user, $request->session()->getId()),
        ]);
    }

    public function destroy(Request $request, string $publicId, BrowserSessionService $browserSessionService, RevokeBrowserSessionAction $revokeBrowserSessionAction): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $sessionId = $browserSessionService->sessionIdFor($user, $publicId);

        abort_if($sessionId === null || $sessionId === $request->session()->getId(), 404);

        $revokeBrowserSessionAction->execute($user, $sessionId);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Signed out of that browser.')]);

        return to_route('sessions.index');
    }

    public function destroyOthers(Request $request, RevokeBrowserSessionsAction $revokeBrowserSessions): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $isComplete = $revokeBrowserSessions->execute($user, $request->session()->getId(), $user);
        Inertia::flash('toast', $isComplete
            ? ['type' => 'success', 'message' => __('Signed out of all other browsers.')]
            : ['type' => 'error', 'message' => __('Browser sessions were revoked. Connected app revocation is incomplete.')]);

        return to_route('sessions.index');
    }
}
