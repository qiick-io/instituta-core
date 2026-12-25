<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\SettingsRepositoryService;
use Illuminate\Http\JsonResponse;

/** Lets a phone add the instance to its Home Screen. On iPhone, only such an app can receive notifications. */
final class WebAppManifestController extends Controller
{
    public function __invoke(SettingsRepositoryService $settings): JsonResponse
    {
        $favicon = $settings->brandingUrls()['faviconUrl'];

        return response()->json([
            'id' => '/',
            'name' => $settings->appName(),
            'short_name' => $settings->appName(),
            'start_url' => '/',
            'scope' => '/',
            'display' => 'standalone',
            'background_color' => '#ffffff',
            'icons' => $favicon !== null ? [['src' => $favicon, 'sizes' => 'any']] : [
                ['src' => '/apple-touch-icon.png', 'sizes' => '180x180', 'type' => 'image/png'],
                ['src' => '/favicon.svg', 'sizes' => 'any', 'type' => 'image/svg+xml'],
            ],
        ], options: JSON_UNESCAPED_SLASHES)->header('Content-Type', 'application/manifest+json')->header('Cache-Control', 'no-cache');
    }
}
