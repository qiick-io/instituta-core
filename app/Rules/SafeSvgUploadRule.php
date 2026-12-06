<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Reject SVG branding uploads that carry script, event handlers, foreignObject or
 * external network references. Clean SVGs still pass; BrandingController keeps its
 * sandbox CSP for defence in depth.
 */
final class SafeSvgUploadRule implements ValidationRule
{
    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile) {
            return;
        }

        $extension = strtolower($value->getClientOriginalExtension() ?: '');
        $mime = strtolower((string) $value->getMimeType());

        if ($extension !== 'svg' && ! str_contains($mime, 'svg')) {
            return;
        }

        $path = $value->getRealPath();
        $contents = is_string($path) && $path !== ''
            ? (string) file_get_contents($path)
            : '';

        if ($contents === '' || $this->isUnsafeSvg($contents)) {
            $fail(__('The :attribute must not contain scripts, event handlers or external references.', [
                'attribute' => $attribute,
            ]));
        }
    }

    private function isUnsafeSvg(string $contents): bool
    {
        return preg_match('/<\s*script\b/i', $contents) === 1
            || preg_match('/<\s*foreignObject\b/i', $contents) === 1
            || preg_match('/\bon[a-z]+\s*=/i', $contents) === 1
            || preg_match('/javascript\s*:/i', $contents) === 1
            || preg_match('/\b(?:xlink:)?href\s*=\s*["\']?\s*https?:/i', $contents) === 1
            || preg_match('/<\s*(?:iframe|embed|object)\b/i', $contents) === 1;
    }
}
