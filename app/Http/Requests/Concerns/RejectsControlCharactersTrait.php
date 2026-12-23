<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use Illuminate\Validation\ValidationException;

/**
 * Rejects C0 control characters (U+0000–U+001F) and DEL (U+007F) in the free-text
 * filter inputs of a list request, before validation runs.
 *
 * Laravel skips non-implicit rules (`string`, `in`, `not_regex`, …) for values
 * that trim to empty, so a lone NUL byte (`"\0"`) would otherwise pass validation
 * and reach the database, where PostgreSQL rejects it and the request fails with
 * a 500. On top of the transformed input this also scans the raw query string,
 * because TrimStrings + ConvertEmptyStringsToNull turn a lone control character
 * into null before {@see prepareForValidation} runs. The pattern only matches
 * single-byte ASCII controls, so valid multi-byte UTF-8 is never rejected.
 */
trait RejectsControlCharactersTrait
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $inputs = $this->all();

        $rawQuery = $this->server('QUERY_STRING');

        if (! is_string($rawQuery) || $rawQuery === '') {
            $rawQuery = $this->getQueryString();
        }

        if (is_string($rawQuery) && $rawQuery !== '') {
            parse_str($rawQuery, $rawInputs);

            foreach ($rawInputs as $key => $value) {
                $inputs[$key] = $value;
            }
        }

        foreach ($inputs as $key => $value) {
            if (is_string($value) && preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                throw ValidationException::withMessages([
                    // A caller can send any text as a key, also a secret: name only the fields this request declares.
                    array_key_exists($key, $this->rules()) ? $key : 'query' => 'A field contains control characters.',
                ]);
            }
        }
    }
}
