<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates a bulk dismiss of open gap reports from the Gaps page.
 */
final class BulkDismissGapsRequest extends FormRequest
{
    public const int MAX_GAPS = 100;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_GAPS],
            'ids.*' => ['required', 'uuid', 'distinct'],
        ];
    }

    /**
     * @return list<string>
     */
    public function gapIds(): array
    {
        /** @var list<string> $gapIds */
        $gapIds = array_values($this->validated('ids'));

        return $gapIds;
    }
}
