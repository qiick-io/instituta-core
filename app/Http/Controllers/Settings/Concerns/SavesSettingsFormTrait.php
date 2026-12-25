<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings\Concerns;

use App\Services\SettingsRepositoryService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Qiick\Settings\StaleSettingException;

/** Saves a settings form only while the settings are still the ones the form was opened with. */
trait SavesSettingsFormTrait
{
    /**
     * A request without `settings_revision` is saved without the check, as before.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException when the settings changed after the form was opened
     */
    private function saveSettingsForm(Request $request, SettingsRepositoryService $settings, array $values): void
    {
        // The settings package refuses a revision without values.
        $hasRevision = $values !== [] && $request->has('settings_revision');

        try {
            $settings->save($values, $hasRevision ? $request->integer('settings_revision') : null);
        } catch (StaleSettingException) {
            throw ValidationException::withMessages([
                'settings_revision' => __('The settings changed after you opened this page. Reload the page, check the values and save again.'),
            ]);
        }
    }
}
