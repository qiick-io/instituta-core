<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Requests\Concerns\RejectsControlCharactersTrait;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Trust-boundary validation for GET /api/v1/items (API key auth already applied).
 */
final class ListItemsRequest extends FormRequest
{
    use RejectsControlCharactersTrait;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'scope' => ['required', 'string'],
            'area' => ['nullable', 'string'],
            'tag' => ['nullable', 'string'],
            'type' => ['nullable', 'string'],
            'cursor' => ['nullable', 'uuid'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
