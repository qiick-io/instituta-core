<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Folder children of the explorer tree: one source, an optional folder path, and a path keyset.
 */
final class ExplorerChildrenRequest extends FormRequest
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
            'source_id' => ['required', 'uuid'],
            'folder' => ['nullable', 'string', 'max:1024', 'not_regex:/\.\./'],
            'cursor' => ['nullable', 'string', 'max:1024'],
        ];
    }

    public function sourceId(): string
    {
        return $this->string('source_id')->toString();
    }

    public function folder(): string
    {
        return trim($this->string('folder')->toString(), '/');
    }

    public function cursor(): ?string
    {
        $cursor = $this->string('cursor')->toString();

        return $cursor === '' ? null : $cursor;
    }
}
