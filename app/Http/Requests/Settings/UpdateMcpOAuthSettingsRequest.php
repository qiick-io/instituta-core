<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Data\McpOAuthSettingsData;
use App\Traits\AuthorizesInstanceSettingsTrait;
use Illuminate\Foundation\Http\FormRequest;

/** Validates the instance-level OAuth gate before it reaches the settings store. */
final class UpdateMcpOAuthSettingsRequest extends FormRequest
{
    use AuthorizesInstanceSettingsTrait;

    /** @return array{is_allowed: list<string>} */
    public function rules(): array
    {
        return ['is_allowed' => ['required', 'boolean']];
    }

    public function settings(): McpOAuthSettingsData
    {
        return new McpOAuthSettingsData($this->boolean('is_allowed'));
    }
}
