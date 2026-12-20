<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ProfileDeleteRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'typed_name' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value !== $this->user()?->name) {
                    $fail(__('The entered name does not match your account.'));
                }
            }],
        ];
    }
}
