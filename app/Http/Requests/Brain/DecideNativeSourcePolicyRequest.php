<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use Illuminate\Foundation\Http\FormRequest;

final class DecideNativeSourcePolicyRequest extends FormRequest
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
            'policy_request_id' => ['required', 'uuid'],
            'accepted' => ['required', 'boolean'],
            'password' => ['required', 'current_password:web'],
            'source_name_confirmation' => ['nullable', 'string', 'max:255'],
        ];
    }
}
