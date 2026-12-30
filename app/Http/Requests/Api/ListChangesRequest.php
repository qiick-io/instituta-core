<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Requests\Concerns\RejectsControlCharactersTrait;
use App\Services\IndexedContractService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Trust-boundary validation for GET /api/v1/changes (#228).
 */
final class ListChangesRequest extends FormRequest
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
            'since' => ['required', 'string', 'max:64'],
            'area' => ['nullable', 'string'],
            'product_id' => ['nullable', 'uuid'],
            'cursor' => ['nullable', 'string', 'max:'.IndexedContractService::MAX_CHANGE_CURSOR_LENGTH],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ];
    }
}
