<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Traits\AuthorizesInstanceSettingsTrait;
use Illuminate\Foundation\Http\FormRequest;

/** Validates the independent CIMD switch on the integrations screen. */
final class UpdateMcpCimdSettingRequest extends FormRequest
{
    use AuthorizesInstanceSettingsTrait;

    /** @return array{is_allowed: list<string>} */
    public function rules(): array
    {
        return ['is_allowed' => ['required', 'boolean']];
    }
}
