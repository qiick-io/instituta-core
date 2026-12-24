<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\UpdateAgentLessonSettingsAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateAgentLessonSettingsRequest;
use App\Models\User;
use App\Services\AgentLessonSettingsService;
use App\Services\SessionBootstrapService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** The lesson switches of a product, and the defaults its client and organisation give it. */
final class AgentLessonSettingsController extends Controller
{
    /** Without an ID the page opens on the scope selected in the header, or on the first one the person manages. */
    public function edit(Request $request, AgentLessonSettingsService $settings, SessionBootstrapService $sessions, ?string $scopeId = null): Response
    {
        $session = $sessions->forRequest($request);
        $options = $settings->manageableScopes($session);

        if ($scopeId === null) {
            abort_if($options === [], 403);
            $selectedId = $session->perimeter?->scopeId;
            $scopeId = in_array($selectedId, array_column($options, 'scope_id'), true) ? $selectedId : $options[0]['scope_id'];
        }

        $scope = $settings->scopeInOwnOrganisation($request->user(), $scopeId);
        abort_if($scope === null, 404);
        Gate::authorize('manageAgentLessons', $scope);

        return Inertia::render('settings/agent-lessons', ['options' => $options, 'lessons' => $settings->form($scope)]);
    }

    /** Returns to where the form was: the settings page, or the drawer in a client's product list. */
    public function update(UpdateAgentLessonSettingsRequest $request, UpdateAgentLessonSettingsAction $update): RedirectResponse
    {
        $actor = $request->user('web');
        abort_unless($actor instanceof User, 403);
        $update->execute($request->scope(), $request->settings(), $actor, $request->boolean('should_apply_below'));

        return back(fallback: route('agent-lessons.edit', $request->scope()));
    }
}
