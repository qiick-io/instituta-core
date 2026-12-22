<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings\Concerns;

use Illuminate\Http\Request;

/**
 * Shared activity-log writer for instance settings section updates (as in qiick-io/excubia-app).
 * Only the saved keys are logged, never their values, except for changes the caller passes as safe to show.
 */
trait LogsInstanceSettingsUpdateTrait
{
    /**
     * @param  array<string, mixed>  $values  the values just saved
     * @param  array<string, array{from: int|null, to: int|null}>  $changes  non-secret changes to record with their values
     */
    protected function logInstanceSettingsUpdate(Request $request, string $section, array $values, array $changes = []): void
    {
        activity()
            ->causedBy($request->user())
            ->useLog('settings')
            ->event('settings_updated')
            ->withProperties([
                'section' => $section,
                'keys' => array_keys($values),
                ...($changes === [] ? [] : ['changes' => $changes]),
            ])
            ->log('Instance settings updated');
    }
}
