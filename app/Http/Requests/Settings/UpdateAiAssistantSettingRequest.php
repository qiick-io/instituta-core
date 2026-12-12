<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Traits\AuthorizesInstanceSettingsTrait;
use Illuminate\Foundation\Http\FormRequest;

/** Validates the assistant switch on AI → Models. */
final class UpdateAiAssistantSettingRequest extends FormRequest
{
    use AuthorizesInstanceSettingsTrait;

    /** @return array{is_enabled: list<string>} */
    public function rules(): array
    {
        return ['is_enabled' => ['required', 'boolean']];
    }
}
