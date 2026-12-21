<?php

declare(strict_types=1);

namespace App\Services;

use GdImage;
use Illuminate\Support\Facades\Storage;

/**
 * Builds the public HTTPS PNG that transactional mail clients fetch for the header logo.
 *
 * Mail clients skip SVG and often skip WebP, and they fetch the image with no cookies.
 * JPEG and WebP uploads are converted to PNG. The URL is rooted in the configured
 * application origin with the scheme forced to HTTPS.
 */
class MailLogoService
{
    /** Raster uploads that can replace the shipped default mark. */
    private const array MAIL_SOURCE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp'];

    public function __construct(private SettingsRepositoryService $settings) {}

    /**
     * Absolute HTTPS URL of the mail header logo.
     */
    public function url(): string
    {
        $path = $this->uploadedLogoPath();

        if ($path === null) {
            return $this->publicHttpsUrl('/apple-touch-icon.png');
        }

        return $this->publicHttpsUrl('/branding/mail-logo?v='.rawurlencode(pathinfo($path, PATHINFO_FILENAME)));
    }

    /**
     * PNG bytes of the uploaded logo, or of the shipped default when conversion is impossible.
     */
    public function pngBytes(): string
    {
        $path = $this->uploadedLogoPath();

        if ($path !== null) {
            $sourceBytes = Storage::disk('local')->get($path);
            $pngBytes = is_string($sourceBytes) ? $this->pngFromRaster($sourceBytes) : null;

            if (is_string($pngBytes)) {
                return $pngBytes;
            }
        }

        return (string) file_get_contents(public_path('apple-touch-icon.png'));
    }

    /**
     * Stored logo path when the file is a supported raster that is still on disk.
     */
    private function uploadedLogoPath(): ?string
    {
        $path = $this->settings->all()[SettingsRepositoryService::BRANDING_ASSETS['logo']] ?? null;

        if (! is_string($path) || $path === '') {
            return null;
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (! in_array($extension, self::MAIL_SOURCE_EXTENSIONS, true)) {
            return null;
        }

        return Storage::disk('local')->exists($path) ? $path : null;
    }

    /**
     * Convert PNG, JPEG or WebP bytes to PNG. Returns null when GD cannot read the source.
     */
    private function pngFromRaster(string $sourceBytes): ?string
    {
        $image = @imagecreatefromstring($sourceBytes);

        if (! $image instanceof GdImage) {
            return null;
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);
        $pngBytes = ob_get_clean();
        imagedestroy($image);

        return is_string($pngBytes) && $pngBytes !== '' ? $pngBytes : null;
    }

    /**
     * Root a path in the configured public origin and force the HTTPS scheme.
     */
    private function publicHttpsUrl(string $path): string
    {
        $origin = rtrim((string) config('app.url'), '/');

        if (str_starts_with($origin, 'http://')) {
            $origin = 'https://'.substr($origin, 7);
        } elseif (! str_starts_with($origin, 'https://')) {
            $origin = 'https://'.$origin;
        }

        return $origin.'/'.ltrim($path, '/');
    }
}
