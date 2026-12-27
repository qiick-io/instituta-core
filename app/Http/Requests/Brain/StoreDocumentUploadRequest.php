<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use Illuminate\Foundation\Http\FormRequest;

/**
 * One file per request, so each file of a drop gets its own status. Type, size and content are
 * checked by the upload action, which answers with a reason the person can act on.
 */
final class StoreDocumentUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file'],
            // A replacement pins the native item and the version the person was reading.
            'stable_key' => ['nullable', 'string', 'max:255'],
            'source_id' => ['required_with:stable_key', 'nullable', 'uuid'],
            'path' => ['required_with:stable_key', 'nullable', 'string', 'max:255'],
            'title' => ['required_with:stable_key', 'nullable', 'string', 'max:255'],
            'base_content_hash' => ['required_with:stable_key', 'nullable', 'string', 'max:128'],
            'base_revision_id' => ['required_with:stable_key', 'nullable', 'uuid'],
        ];
    }
}
