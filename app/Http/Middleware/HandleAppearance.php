<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\SettingsRepositoryService;
use App\Services\ThemePresetService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Share appearance cookie / instance default, theme CSS and favicon with app.blade.php.
 */
class HandleAppearance
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $settings = app(SettingsRepositoryService::class);
        $appearanceCookie = $request->cookie('appearance');

        View::share(
            'appearance',
            in_array($appearanceCookie, SettingsRepositoryService::APPEARANCES, true)
                ? $appearanceCookie
                : $settings->defaultAppearance(),
        );
        View::share(
            'accessibilityHighContrast',
            $request->cookie('accessibility_high_contrast') === '1',
        );
        View::share(
            'accessibilityReduceMotion',
            $request->cookie('accessibility_reduce_motion') === '1',
        );
        View::share('projectThemeCss', app(ThemePresetService::class)->current());
        View::share('projectFaviconUrl', $settings->brandingUrls()['faviconUrl']);

        return $next($request);
    }
}
