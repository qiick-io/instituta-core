<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Services\ActivityRetentionService;
use App\Services\SettingsRepositoryService;
use App\Traits\AuthorizesInstanceSettingsTrait;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates Settings → General: instance name, description, bug report link and activity retention.
 */
final class UpdateInstanceSettingsRequest extends FormRequest
{
    use AuthorizesInstanceSettingsTrait;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'organisation_name' => ['sometimes', 'required', 'string', 'max:255'],
            'app_name' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'report_bug_url' => ['nullable', 'url:http,https', 'max:2048'],
            'activity_retention_days' => ['required', 'integer', 'min:'.SettingsRepositoryService::MIN_ACTIVITY_RETENTION_DAYS, 'max:'.ActivityRetentionService::MAXIMUM_AGE_DAYS],
            SettingsRepositoryService::ACTIVITY_KEEP_LATEST => ['required', 'integer', 'min:0'],
            SettingsRepositoryService::ACTIVITY_MAX_ROWS => ['present', 'nullable', 'integer', 'min:1'],
            SettingsRepositoryService::PUSH_ENABLED => ['sometimes', 'required', 'boolean'],
        ];
    }

    /**
     * Values to store: empty text becomes null.
     *
     * @return array{app_name: string|null, description: string|null, report_bug_url: string|null, activity_retention_days: int, activity_keep_latest: int, activity_max_rows: int|null, is_push_enabled?: bool}
     */
    public function settings(): array
    {
        return [
            'app_name' => $this->string('app_name')->trim()->toString() ?: null,
            'description' => $this->string('description')->trim()->toString() ?: null,
            'report_bug_url' => $this->string('report_bug_url')->trim()->toString() ?: null,
            'activity_retention_days' => $this->integer('activity_retention_days'),
            SettingsRepositoryService::ACTIVITY_KEEP_LATEST => $this->integer(SettingsRepositoryService::ACTIVITY_KEEP_LATEST),
            SettingsRepositoryService::ACTIVITY_MAX_ROWS => $this->filled(SettingsRepositoryService::ACTIVITY_MAX_ROWS)
                ? $this->integer(SettingsRepositoryService::ACTIVITY_MAX_ROWS)
                : null,
            ...($this->has(SettingsRepositoryService::PUSH_ENABLED)
                ? [SettingsRepositoryService::PUSH_ENABLED => $this->boolean(SettingsRepositoryService::PUSH_ENABLED)]
                : []),
        ];
    }
}
