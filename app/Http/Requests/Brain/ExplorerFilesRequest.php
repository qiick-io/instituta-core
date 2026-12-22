<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Explorer file search: title or path, ordered by path with a keyset cursor.
 */
final class ExplorerFilesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'search' => ['required', 'string', 'min:1', 'max:200'],
            'cursor' => ['nullable', 'string', 'max:1024'],
        ];
    }

    public function search(): string
    {
        return $this->string('search')->trim()->toString();
    }

    public function cursor(): ?string
    {
        $cursor = $this->string('cursor')->toString();

        return $cursor === '' ? null : $cursor;
    }
}
