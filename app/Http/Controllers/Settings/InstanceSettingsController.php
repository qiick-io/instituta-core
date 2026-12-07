<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\RenameOrganisationAction;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsInstanceSettingsUpdateTrait;
use App\Http\Requests\Settings\UpdateInstanceSettingsRequest;
use App\Services\SessionPerimeterService;
use App\Services\SettingsRepositoryService;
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

    public function __construct(
        private readonly SettingsRepositoryService $settings,
        private readonly SessionPerimeterService $sessions,
    ) {}

    public function edit(Request $request): Response
    {
        return Inertia::render('settings/general', [
            'organisationName' => $this->sessions->homeOrganisation($request)?->name,
            'instance' => $this->settings->forEditOnly([
                'app_name',
                'description',
                'report_bug_url',
                'activity_retention_days',
            ]),
        ]);
    }

    public function update(UpdateInstanceSettingsRequest $request, RenameOrganisationAction $renameOrganisation): RedirectResponse
    {
        $values = $request->settings();
        $renamedOrganisation = [];

        if ($request->has('organisation_name')) {
            $organisation = $this->sessions->homeOrganisation($request);
            abort_if($organisation === null, 404);
            $name = $request->string('organisation_name')->toString();
            $renameOrganisation->execute($organisation, $name);
            $renamedOrganisation = ['organisation_name' => $name];
        }

        $this->settings->save($values);
        $this->logInstanceSettingsUpdate($request, 'general', $values + $renamedOrganisation);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Settings saved.')]);

        return to_route('instance.edit');
    }
}
