<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Services\NativeProposalIntakeService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** The Markdown a signed-in person is writing, within the byte size of a native document. */
final class PreviewMarkdownRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['body' => ['present', 'nullable', 'string', static function (string $attribute, mixed $value, Closure $fail): void {
            // Bytes, as on save, so the editor never previews a note it cannot store.
            if (is_string($value) && strlen($value) > NativeProposalIntakeService::MAX_BODY_BYTES) {
                $fail('Native Markdown must be at most 64 KiB.');
            }
        }]];
    }
}
