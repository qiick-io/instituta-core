<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\Health\ReadinessChecksService;
use Inertia\Inertia;
use Inertia\Response;

/**
 * System → System: readiness checks and the running application version.
 */
final class SystemSettingsController extends Controller
{
    public function index(ReadinessChecksService $readiness): Response
    {
        $checks = $readiness->run();
        $isReady = ! in_array('fail', $checks, true);

        return Inertia::render('settings/system/system', [
            'status' => $isReady ? 'ok' : 'fail',
            'checks' => $checks,
            'version' => self::applicationVersion(),
            'phpVersion' => PHP_VERSION,
            'laravelVersion' => app()->version(),
            'environment' => (string) config('app.env'),
        ]);
    }

    private static function applicationVersion(): string
    {
        $composerPath = base_path('composer.json');

        if (! is_readable($composerPath)) {
            return (string) config('app.env');
        }

        $composer = json_decode((string) file_get_contents($composerPath), true);
        $version = is_array($composer) ? ($composer['version'] ?? null) : null;

        return is_string($version) && $version !== ''
            ? $version
            : (string) config('app.env');
    }
}
