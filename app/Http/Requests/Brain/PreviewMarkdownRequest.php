<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use Illuminate\Foundation\Http\FormRequest;

/** The Markdown a signed-in person is writing, within the size of a native document. */
final class PreviewMarkdownRequest extends FormRequest
{
    private const int MAX_BODY_CHARACTERS = 65_536;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['body' => ['present', 'nullable', 'string', 'max:'.self::MAX_BODY_CHARACTERS]];
    }
}
