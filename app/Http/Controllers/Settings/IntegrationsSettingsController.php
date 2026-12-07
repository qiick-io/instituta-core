<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\UpdateMcpOAuthSettingAction;
use App\Enums\PermissionEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateMcpOAuthSettingsRequest;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\GitAllowedHostService;
use App\Services\GitCredentialsService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SessionPerimeterService;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Qiick\McpOAuth\Exceptions\McpOAuthCannotBeEnabledException;
use Qiick\McpOAuth\McpOAuthServer;

/**
 * Instance → Integrations: remote AI clients and organisation Git credentials.
 */
final class IntegrationsSettingsController extends Controller
{
    public function __construct(
        private readonly SessionPerimeterService $sessions,
        private readonly GitCredentialsService $credentials,
        private readonly GitAllowedHostService $hosts,
        private readonly PerimeterScopeColumnsService $scopeColumns,
        private readonly EffectivePermissionResolverService $permissions,
    ) {}

    public function edit(Request $request, SettingsRepositoryService $settings, McpOAuthServer $oauth): Response
    {
        $user = $request->user();
        $canManageGitCredentials = $user instanceof User
            && $this->permissions->hasPermission($user, PermissionEnum::CanManageGitCredentials->value);

        $organisation = $canManageGitCredentials ? $this->organisation($request) : null;

        return Inertia::render('settings/integrations', [
            'canManageGitCredentials' => $canManageGitCredentials,
            'credentials' => $organisation === null ? [] : $this->credentials->listFor($organisation),
            'allowedHosts' => $canManageGitCredentials ? $this->hosts->allowedHosts() : [],
            'hasOrganisation' => $organisation !== null,
            'canAddSource' => $organisation !== null
                && Gate::allows('create', [Source::class, $this->sessions->optionalPerimeter($request)]),
            'integrationsUrl' => route('instance.integrations.edit'),
            'mcpOAuth' => [
                'isAllowed' => $settings->isMcpOAuthAllowed(),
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

    private function organisation(Request $request): ?Organisation
    {
        $perimeter = $this->sessions->optionalPerimeter($request);

        if ($perimeter === null) {
            return null;
        }

        [$organisationId] = $this->scopeColumns->columnsFor($perimeter);

        return is_string($organisationId) ? Organisation::query()->find($organisationId) : null;
    }
}
