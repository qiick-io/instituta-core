<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Str;

/** The slug a name suggests, the same for the forms and the MCP tools. */
final class SlugSuggestionService
{
    /** The ceiling of the create forms. */
    public const int MAX_LENGTH = 64;

    public const string PATTERN = '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/';

    /** Empty when the name has no letter or digit that a slug can hold. */
    public static function forName(string $name): string
    {
        return rtrim(substr(Str::slug($name), 0, self::MAX_LENGTH), '-');
    }
}
