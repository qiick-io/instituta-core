<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsInstanceSettingsUpdateTrait;
use App\Http\Controllers\Settings\Concerns\SavesSettingsFormTrait;
use App\Http\Requests\Settings\UpdateInstanceSecuritySettingsRequest;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → Authentication & security: password policy, login rate limit, lockout,
 * required two-factor authentication and the never-ingest denylist. Excubia's SSO section is left out:
 * Signaculum is the identity provider and has no upstream IdP in v1. Instance admins only
 * (SettingPolicy).
 */
final class InstanceSecuritySettingsController extends Controller
{
    use LogsInstanceSettingsUpdateTrait;
    use SavesSettingsFormTrait;

    public function __construct(private readonly SettingsRepositoryService $settings) {}

    public function edit(): Response
    {
        return Inertia::render('settings/authentication-security', [
            'settingsRevision' => $this->settings->revision(),
            'instance' => $this->settings->forEditOnly([
                'login_max_attempts',
                'login_lockout_threshold',
                'login_lockout_minutes',
                'two_factor_required',
                'password_reject_compromised',
                SettingsRepositoryService::INGEST_DENYLIST,
            ]),
        ]);
    }

    public function update(UpdateInstanceSecuritySettingsRequest $request): RedirectResponse
    {
        $values = $request->settings();
        $this->saveSettingsForm($request, $this->settings, $values);
        $this->logInstanceSettingsUpdate($request, 'security', $values);

        return to_route('instance.security.edit');
    }
}
