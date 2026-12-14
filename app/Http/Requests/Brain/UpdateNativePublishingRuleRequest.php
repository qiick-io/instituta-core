<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Enums\NativePublishingModeEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateNativePublishingRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('web') !== null && $this->bearerToken() === null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'scope_id' => ['required', 'uuid'],
            'mode' => ['nullable', Rule::enum(NativePublishingModeEnum::class)],
            'four_eyes' => ['required', 'boolean'],
            'source_override' => ['required', 'boolean'],
            'areas' => ['present', 'array', 'list', 'max:100'],
            'areas.*' => ['required', 'string', 'max:64', 'distinct:strict'],
        ];
    }
}
