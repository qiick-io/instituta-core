<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use Illuminate\Support\Str;

/**
 * Fills an omitted create-form slug from the name with Laravel `Str::slug`,
 * matching `@qiick/slugify` / `useSlugAutofill` on the client.
 *
 * Explicit slug values (including blank or malformed) are left for validation.
 */
trait DerivesSlugFromNameTrait
{
    /**
     * Maximum slug length after derivation (matches the create-form ceiling).
     */
    private const DERIVED_SLUG_MAX_LENGTH = 64;

    protected function prepareForValidation(): void
    {
        if ($this->exists('slug')) {
            return;
        }

        $name = $this->input('name');

        if (! is_string($name) || $name === '') {
            return;
        }

        $suggestion = Str::slug($name);

        if (strlen($suggestion) > self::DERIVED_SLUG_MAX_LENGTH) {
            $suggestion = rtrim(substr($suggestion, 0, self::DERIVED_SLUG_MAX_LENGTH), '-');
        }

        $this->merge([
            'slug' => $suggestion,
        ]);
    }
}
