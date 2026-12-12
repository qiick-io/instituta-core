<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\UpdateMcpOAuthSettingAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateMcpCimdSettingRequest;
use App\Http\Requests\Settings\UpdateMcpOAuthSettingsRequest;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Qiick\McpOAuth\Exceptions\McpOAuthCannotBeEnabledException;
use Qiick\McpOAuth\McpOAuthServer;

/**
 * Instance → Integrations: remote AI clients.
 */
final class IntegrationsSettingsController extends Controller
{
    public function edit(SettingsRepositoryService $settings, McpOAuthServer $oauth): Response
    {
        return Inertia::render('settings/integrations', [
            'mcpOAuth' => [
                'isAllowed' => $settings->isMcpOAuthAllowed(),
                'isCimdEnabled' => $settings->isMcpCimdAllowed(),
                'hasValidIssuer' => $oauth->hasAbsoluteIssuer(),
                'url' => $oauth->resourceIdentifier(),
            ],
        ]);
    }

    public function updateMcpOAuth(UpdateMcpOAuthSettingsRequest $request, UpdateMcpOAuthSettingAction $action): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        try {
            $action->execute($request->settings(), $user);
        } catch (McpOAuthCannotBeEnabledException $exception) {
            return back()->withErrors(['is_allowed' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Settings saved.')]);

        return to_route('instance.integrations.edit');
    }

    public function updateCimd(UpdateMcpCimdSettingRequest $request, UpdateMcpOAuthSettingAction $action): RedirectResponse
    {
        $administrator = $request->user();
        abort_unless($administrator instanceof User, 403);
        $action->updateCimd($request->boolean('is_allowed'), $administrator);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Settings saved.')]);

        return to_route('instance.integrations.edit');
    }
}
