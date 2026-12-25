<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\SaveBrandingFilesAction;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsInstanceSettingsUpdateTrait;
use App\Http\Controllers\Settings\Concerns\SavesSettingsFormTrait;
use App\Http\Requests\Settings\UpdateAppearanceSettingsRequest;
use App\Models\Setting;
use App\Services\SettingsRepositoryService;
use App\Services\ThemePresetService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Instance theme and branding for super-admins. Previous personal appearance
 * bookmarks follow the display preferences to Profile.
 */
final class AppearanceSettingsController extends Controller
{
    use LogsInstanceSettingsUpdateTrait;
    use SavesSettingsFormTrait;

    public function __construct(
        private readonly SettingsRepositoryService $settings,
        private readonly ThemePresetService $themePresets,
    ) {}

    public function edit(Request $request): Response|RedirectResponse
    {
        if (! $request->user()?->can('update', Setting::class)) {
            return to_route('profile.edit')->withFragment('appearance');
        }

        return Inertia::render('settings/appearance', [
            'settingsRevision' => $this->settings->revision(),
            'appearance' => [
                'theme_preset' => $this->settings->themePreset(),
                'project_color' => $this->settings->projectColor(),
                'project_color_dark' => $this->settings->projectColorDark(),
                'default_appearance' => $this->settings->defaultAppearance(),
                'theme_presets' => $this->themePresets->catalog(),
                'brand_passes_aa' => $this->themePresets->current()['brandPassesAa'],
                'branding' => $this->settings->brandingUrls(),
            ],
        ]);
    }

    public function update(UpdateAppearanceSettingsRequest $request, SaveBrandingFilesAction $saveBranding): RedirectResponse
    {
        $values = $request->settings();
        $this->saveSettingsForm($request, $this->settings, $values);
        $saveBranding->execute($request->brandingUploads(), $request->brandingRemovals());
        $this->logInstanceSettingsUpdate($request, 'appearance', $values);

        return to_route('appearance.edit');
    }
}
