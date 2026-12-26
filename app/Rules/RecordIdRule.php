<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** One reading of a submitted record ID for validation, access checks, identity confirmation and writes. */
final class RecordIdRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (self::parse($value) === null) {
            $fail('validation.integer')->translate();
        }
    }

    /** Browser forms send digits as strings. Any other type is refused rather than converted. */
    public static function parse(mixed $value): ?int
    {
        if (! is_int($value) && (! is_string($value) || ! ctype_digit($value))) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($id) ? $id : null;
    }

    /**
     * The IDs of a list, or null when any entry is not a record ID.
     *
     * @param  array<array-key, mixed>  $values
     * @return list<int>|null
     */
    public static function parseList(array $values): ?array
    {
        $ids = [];

        foreach ($values as $value) {
            $id = self::parse($value);

            if ($id === null) {
                return null;
            }

            $ids[] = $id;
        }

        return $ids;
    }
}
