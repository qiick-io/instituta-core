<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * Keeps user uploads to raster formats that can safely share the application's origin.
 */
final class BrandingImageRule implements ValidationRule
{
    /** Content types to send for files saved under their validated extensions. */
    private const array CONTENT_TYPES = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
    ];

    public static function contentTypeForPath(?string $path): ?string
    {
        return self::CONTENT_TYPES[strtolower(pathinfo($path ?? '', PATHINFO_EXTENSION))] ?? null;
    }

    /**
     * Match the filename extension to the MIME type detected from the uploaded bytes.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $expectedType = $value instanceof UploadedFile ? self::contentTypeForPath($value->getClientOriginalName()) : null;
        $detectedType = $value instanceof UploadedFile ? $value->getMimeType() : null;

        if ($expectedType === 'image/x-icon' && $detectedType === 'image/vnd.microsoft.icon') {
            $detectedType = 'image/x-icon';
        }

        if ($expectedType === null || $expectedType !== $detectedType) {
            $fail('validation.mimes')->translate(['values' => 'PNG, JPEG, WebP, ICO']);
        }
    }
}
