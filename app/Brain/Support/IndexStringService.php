<?php

declare(strict_types=1);

namespace App\Brain\Support;

/** Fits source content into the existing index columns while keeping short references intact. */
final class IndexStringService
{
    public const int STRING_LIMIT = 255;

    private const int HASH_LENGTH = 16;

    private const int TEXT_BYTE_LIMIT = 65_535;

    public static function fit(string $value): string
    {
        return self::fitWithExtension($value, '');
    }

    /** Keep the extension so indexed assets can still be recognised by their file type. */
    public static function fitPath(string $path): string
    {
        $extension = pathinfo($path, PATHINFO_EXTENSION);

        return self::fitWithExtension($path, $extension === '' ? '' : '.'.$extension);
    }

    public static function fitText(string $value): string
    {
        return mb_strcut($value, 0, self::TEXT_BYTE_LIMIT, 'UTF-8');
    }

    private static function fitWithExtension(string $value, string $extension): string
    {
        if (mb_strlen($value, 'UTF-8') <= self::STRING_LIMIT) {
            return $value;
        }

        $suffix = '~'.substr(hash('sha256', $value), 0, self::HASH_LENGTH);
        $prefixLength = self::STRING_LIMIT - strlen($suffix);

        if (mb_strlen($extension, 'UTF-8') < $prefixLength) {
            $prefixLength -= mb_strlen($extension, 'UTF-8');
            $suffix .= $extension;
        }

        return mb_substr($value, 0, $prefixLength, 'UTF-8').$suffix;
    }
}
