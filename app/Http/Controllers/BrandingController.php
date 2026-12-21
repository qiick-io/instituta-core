<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\MailLogoService;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves the uploaded logo, dark logo and favicon (Settings → Appearance). Public: the login
 * page and the favicon need them before sign-in. The URL carries the file name, so browsers
 * may cache it for a long time. New uploads are raster-only (PNG / JPEG / WebP / ICO); the
 * sandbox CSP stays so any previously stored SVG cannot run script when opened alone.
 */
final class BrandingController extends Controller
{
    public function show(string $asset, SettingsRepositoryService $settings): StreamedResponse
    {
        abort_unless(array_key_exists($asset, SettingsRepositoryService::BRANDING_ASSETS), 404);

        $path = $settings->all()[SettingsRepositoryService::BRANDING_ASSETS[$asset]] ?? null;

        abort_unless(is_string($path) && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            // Defence in depth for any previously stored SVG (new uploads reject SVG).
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ]);
    }

    /**
     * Public PNG rendition of the uploaded logo for transactional mail clients.
     */
    public function mailLogo(MailLogoService $mailLogo): Response
    {
        return response($mailLogo->pngBytes(), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
