<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use Illuminate\Support\Str;

/**
 * Fills a blank create-form slug from the name with Laravel `Str::slug`,
 * matching `@qiick/slugify` / `useSlugAutofill` on the client.
 */
trait DerivesSlugFromNameTrait
{
    protected function prepareForValidation(): void
    {
        $slug = $this->input('slug');

        if (is_string($slug) && $slug !== '') {
            return;
        }

        $name = $this->input('name');

        if (! is_string($name) || $name === '') {
            return;
        }

        $this->merge([
            'slug' => Str::slug($name),
        ]);
    }
}
