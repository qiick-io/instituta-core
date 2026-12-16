<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain\Concerns;

use App\Brain\Enums\VisibilityEnum;
use App\Enums\SourceAdapterEnum;
use App\Enums\SourceProviderEnum;
use App\Models\GitCredential;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SessionPerimeterService;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The source fields shared by create and edit on the Sources page (#201).
 */
trait ValidatesSourceFormTrait
{
    /**
     * @return array<string, mixed>
     */
    protected function sourceFormRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'provider' => ['required', Rule::enum(SourceProviderEnum::class)->only(SourceProviderEnum::SYNCABLE)],
            'remote_url' => ['nullable', 'required_unless:provider,local', 'string', 'max:2048'],
            'local_path' => ['nullable', 'required_if:provider,local', 'string', 'max:2048'],
            'ref' => ['nullable', 'string', 'max:255'],
            'path' => ['nullable', 'string', 'max:512'],
            'adapter' => ['required', Rule::enum(SourceAdapterEnum::class)],
            'default_visibility' => ['required', Rule::enum(VisibilityEnum::class)],
            'is_shared' => ['boolean'],
            'sync_interval_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'git_credential_id' => ['nullable', 'uuid'],
        ];
    }

    /**
     * Ensures a linked credential belongs to this organisation and matches the remote host (#492).
     */
    protected function validateGitCredentialAssignment(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $credentialId = $this->input('git_credential_id');

            if (! is_string($credentialId) || $credentialId === '') {
                return;
            }

            $perimeter = app(SessionPerimeterService::class)->optionalPerimeter($this);
            $organisationId = $perimeter === null
                ? null
                : app(PerimeterScopeColumnsService::class)->columnsFor($perimeter)[0];

            if (! is_string($organisationId)) {
                $validator->errors()->add('git_credential_id', 'An organisation perimeter is required to assign a Git credential.');

                return;
            }

            $credential = GitCredential::query()->active()->where('organisation_id', $organisationId)->find($credentialId);

            if ($credential === null || $credential->organisation_id !== $organisationId) {
                $validator->errors()->add('git_credential_id', 'The Git credential must belong to this organisation and be unexpired.');

                return;
            }

            $remoteUrl = $this->input('remote_url');
            $host = is_string($remoteUrl) ? (parse_url($remoteUrl, PHP_URL_HOST) ?: null) : null;

            if (! is_string($host) || strtolower($host) !== strtolower($credential->host)) {
                $validator->errors()->add('git_credential_id', 'The Git credential host must match the repository host.');
            }
        });
    }
}
