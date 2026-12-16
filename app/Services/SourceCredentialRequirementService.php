<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\SourceFormData;
use App\Enums\SourceProviderEnum;
use App\Models\GitCredential;
use Illuminate\Validation\ValidationException;

/** Checks repository access before persisting a new remote without a selected credential. */
final readonly class SourceCredentialRequirementService
{
    public function __construct(private TestGitCredentialConnectionService $tester) {}

    /** @throws ValidationException When a remote requires a credential and no usable fallback exists. */
    public function validate(SourceFormData $form, string $organisationId): void
    {
        if ($form->provider === SourceProviderEnum::Local || $form->remoteUrl === null || $form->gitCredentialId !== null
            || ! $this->tester->requiresCredential($form->remoteUrl)) {
            return;
        }

        $names = GitCredential::query()->active()
            ->where('organisation_id', $organisationId)
            ->whereHost(strtolower((string) parse_url($form->remoteUrl, PHP_URL_HOST)))
            ->limit(2)
            ->pluck('name');

        $message = $names->count() === 1
            ? __('sources.credential_required_named', ['name' => $names->first()])
            : __('sources.credential_required');

        throw ValidationException::withMessages(['git_credential_id' => $message]);
    }

    /** Recheck a binding against current data after locking the organisation and any existing source. */
    public function validateBinding(string $organisationId, ?string $remoteUrl, ?string $credentialId): void
    {
        if ($credentialId === null) {
            return;
        }

        $credential = GitCredential::query()->active()->where('organisation_id', $organisationId)
            ->whereHost(strtolower((string) parse_url($remoteUrl ?? '', PHP_URL_HOST)))
            ->sharedLock()->find($credentialId);

        if ($credential === null) {
            throw ValidationException::withMessages(['git_credential_id' => __('sources.check_again')]);
        }
    }
}
