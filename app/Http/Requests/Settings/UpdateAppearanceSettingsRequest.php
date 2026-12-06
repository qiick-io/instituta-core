<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Enums\ThemePresetEnum;
use App\Rules\SafeSvgUploadRule;
use App\Services\SettingsRepositoryService;
use App\Traits\AuthorizesInstanceSettingsTrait;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * Validates Settings → Appearance: theme preset, optional custom brand colours, logos,
 * favicon and the default light/dark/system theme.
 */
final class UpdateAppearanceSettingsRequest extends FormRequest
{
    use AuthorizesInstanceSettingsTrait;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'theme_preset' => ['required', 'string', Rule::in(ThemePresetEnum::values())],
            'project_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'project_color_dark' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'default_appearance' => ['required', 'string', Rule::in(SettingsRepositoryService::APPEARANCES)],
            'project_logo' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp,svg', 'max:1024', new SafeSvgUploadRule],
            'project_logo_dark' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp,svg', 'max:1024', new SafeSvgUploadRule],
            'public_favicon' => ['nullable', 'file', 'mimes:ico,png,svg', 'max:512', new SafeSvgUploadRule],
            'remove_files' => ['array'],
            'remove_files.*' => ['string', Rule::in(array_values(SettingsRepositoryService::BRANDING_ASSETS))],
        ];
    }

    /**
     * The uploaded branding files, keyed by setting (`project_logo`, …).
     *
     * @return array<string, UploadedFile>
     */
    public function brandingUploads(): array
    {
        $keys = array_values(SettingsRepositoryService::BRANDING_ASSETS);

        /** @var array<string, string> $keyed */
        $keyed = array_combine($keys, $keys);

        return array_filter(
            array_map(
                fn (string $key): ?UploadedFile => $this->file($key),
                $keyed,
            ),
        );
    }

    /**
     * Branding files to clear (setting keys).
     *
     * @return list<string>
     */
    public function brandingRemovals(): array
    {
        return array_values(array_map('strval', (array) $this->input('remove_files', [])));
    }

    /**
     * @return array{theme_preset: string, project_color: string|null, project_color_dark: string|null, default_appearance: string}
     */
    public function settings(): array
    {
        return [
            'theme_preset' => $this->string('theme_preset')->toString(),
            'project_color' => $this->string('project_color')->toString() ?: null,
            'project_color_dark' => $this->string('project_color_dark')->toString() ?: null,
            'default_appearance' => $this->string('default_appearance')->toString(),
        ];
    }

    /**
     * A request without `theme_preset` keeps the stored preset, as in externa-core.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->filled('theme_preset')) {
            $this->merge(['theme_preset' => app(SettingsRepositoryService::class)->themePreset()]);
        }
    }
}
