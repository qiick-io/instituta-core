<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Rules\BrandingImageRule;
use App\Services\PrivateFileStorageService;
use App\Services\SettingsRepositoryService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves the uploaded logo, dark logo and favicon (Settings → Appearance). Public: the login
 * page and the favicon need them before sign-in. URLs are versioned for caching, and
 * the response declares the type from the raster allowlist.
 */
final class BrandingController extends Controller
{
    public function show(string $asset, SettingsRepositoryService $settings, PrivateFileStorageService $files): StreamedResponse
    {
        abort_unless(array_key_exists($asset, SettingsRepositoryService::BRANDING_ASSETS), 404);

        $path = $settings->all()[SettingsRepositoryService::BRANDING_ASSETS[$asset]] ?? null;

        $contentType = BrandingImageRule::contentTypeForPath(is_string($path) ? $path : null);

        abort_unless(is_string($path) && $contentType !== null, 404);
        $disk = $files->diskWithLegacyBranding($path);
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ]);
    }
}
