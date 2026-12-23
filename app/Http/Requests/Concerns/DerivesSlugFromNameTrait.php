<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Services\SlugSuggestionService;

/**
 * Fills an omitted create-form slug from the name with Laravel `Str::slug`,
 * matching `@qiick/slugify` / `useSlugAutofill` on the client.
 *
 * Explicit slug values (including blank or malformed) are left for validation.
 */
trait DerivesSlugFromNameTrait
{
    protected function prepareForValidation(): void
    {
        if ($this->exists('slug')) {
            return;
        }

        $name = $this->input('name');

        if (! is_string($name) || $name === '') {
            return;
        }

        $this->merge([
            'slug' => SlugSuggestionService::forName($name),
        ]);
    }
}
