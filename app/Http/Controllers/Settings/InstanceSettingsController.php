<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\RenameOrganisationAction;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsInstanceSettingsUpdateTrait;
use App\Http\Controllers\Settings\Concerns\SavesSettingsFormTrait;
use App\Http\Requests\Settings\UpdateInstanceSettingsRequest;
use App\Services\ActivityRetentionService;
use App\Services\SessionPerimeterService;
use App\Services\SettingsRepositoryService;
use App\Services\WebPush\WebPushService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → General: the instance name, description, bug report link and activity
 * retention, as Excubia's project settings. Instance admins only (SettingPolicy).
 */
final class InstanceSettingsController extends Controller
{
    use LogsInstanceSettingsUpdateTrait;
    use SavesSettingsFormTrait;

    public function __construct(
        private readonly SettingsRepositoryService $settings,
        private readonly SessionPerimeterService $sessions,
        private readonly ActivityRetentionService $retention,
        private readonly WebPushService $push,
    ) {}

    public function edit(Request $request): Response
    {
        return Inertia::render('settings/general', [
            'settingsRevision' => $this->settings->revision(),
            'organisationName' => $this->sessions->homeOrganisation($request)?->name,
            'instance' => $this->settings->forEditOnly([
                'app_name',
                'description',
                'report_bug_url',
                SettingsRepositoryService::PUSH_ENABLED,
            ]) + $this->settings->activityRetention(),
            'isPushConfigured' => $this->push->isConfigured(),
            'activityRetention' => $this->retention->floors() + ['lastPurge' => $this->retention->lastPurge()],
            'activityRetentionReadiness' => Inertia::defer(fn (): array => $this->retention->readiness()),
        ]);
    }

    public function update(UpdateInstanceSettingsRequest $request, RenameOrganisationAction $renameOrganisation): RedirectResponse
    {
        $values = $request->settings();
        $renamedOrganisation = $request->has('organisation_name')
            ? ['organisation_name' => $request->string('organisation_name')->toString()]
            : [];
        $previousRetention = $this->settings->activityRetention();

        $organisation = $renamedOrganisation === [] ? null : $this->sessions->homeOrganisation($request);
        abort_if($renamedOrganisation !== [] && $organisation === null, 404);

        // First, so a refused save does not leave the new organisation name behind.
        $this->saveSettingsForm($request, $this->settings, $values);

        if ($organisation !== null) {
            $renameOrganisation->execute($organisation, $renamedOrganisation['organisation_name']);
        }

        $retentionChanges = [];

        foreach ($this->settings->activityRetention() as $key => $value) {
            if ($value !== $previousRetention[$key]) {
                $retentionChanges[$key] = ['from' => $previousRetention[$key], 'to' => $value];
            }
        }

        $this->logInstanceSettingsUpdate($request, 'general', $values + $renamedOrganisation, $retentionChanges);

        return to_route('instance.edit');
    }
}
