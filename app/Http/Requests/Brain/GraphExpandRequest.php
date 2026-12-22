<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Neighbours to merge into the bounded graph: the ids already on the canvas.
 */
final class GraphExpandRequest extends FormRequest
{
    /** Ids already on the canvas that expand may skip; larger than the first-paint cap. */
    private const int SHOWN_IDS_LIMIT = 1000;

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
            'shown' => ['nullable', 'string', 'max:40000'],
        ];
    }

    /**
     * @return list<string>
     */
    public function shownIds(): array
    {
        return array_values($this->string('shown')->explode(',')
            ->map(static fn (string $id): string => trim($id))
            ->filter(static fn (string $id): bool => $id !== '')
            ->unique()
            ->take(self::SHOWN_IDS_LIMIT)
            ->all());
    }
}
