<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Data\McpOAuthSettingsData;
use App\Traits\AuthorizesInstanceSettingsTrait;
use Illuminate\Foundation\Http\FormRequest;

/** Validates the OAuth and CIMD switches of the integrations screen. A switch left out keeps its value. */
final class UpdateMcpOAuthSettingsRequest extends FormRequest
{
    use AuthorizesInstanceSettingsTrait;

    /** @return array{is_allowed: list<string>, is_cimd_allowed: list<string>} */
    public function rules(): array
    {
        return [
            'is_allowed' => ['required_without:is_cimd_allowed', 'boolean'],
            'is_cimd_allowed' => ['required_without:is_allowed', 'boolean'],
        ];
    }

    public function settings(): McpOAuthSettingsData
    {
        return new McpOAuthSettingsData($this->boolean('is_allowed'));
    }
}
