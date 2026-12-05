<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\File;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Instance → Performance: cache and queue drivers plus bootstrap cache presence.
 */
final class PerformanceSettingsController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('settings/instance/performance', [
            'status' => [
                'cacheStore' => (string) config('cache.default'),
                'queueConnection' => (string) config('queue.default'),
                'appEnv' => (string) config('app.env'),
                'appDebug' => (bool) config('app.debug'),
            ],
            'bootstrap' => [
                'configCached' => File::exists(base_path('bootstrap/cache/config.php')),
                'routesCached' => File::exists(base_path('bootstrap/cache/routes-v7.php')),
                'eventsCached' => File::exists(base_path('bootstrap/cache/events.php')),
            ],
        ]);
    }
}
