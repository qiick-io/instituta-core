<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\GitCredentialFormData;
use App\Enums\GitCredentialKindEnum;
use App\Models\GitCredential;
use App\Models\Organisation;
use App\Models\User;
use App\Services\GitAllowedHostService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Updates a Git credential. The secret is replaced only when a new value is typed (#492).
 */
final class UpdateGitCredentialAction
{
    public function __construct(
        private readonly GitAllowedHostService $hosts = new GitAllowedHostService,
    ) {}

    public function execute(GitCredential $credential, GitCredentialFormData $data, User $actor): GitCredential
    {
        $this->assertKindRules($data);
        $this->hosts->assertHostAllowed($data->host);

        return DB::transaction(function () use ($credential, $data, $actor): GitCredential {
            Organisation::query()->lockForUpdate()->findOrFail($credential->organisation_id);
            $current = GitCredential::query()->where('organisation_id', $credential->organisation_id)
                ->lockForUpdate()->findOrFail($credential->id);

            if ($current->host !== $data->host && ($data->secret === null || $data->secret === '')) {
                throw new InvalidArgumentException('A replacement secret is required when changing the credential host.');
            }

            return $this->store($current, $data, $actor);
        }, attempts: 3);
    }

    private function store(GitCredential $credential, GitCredentialFormData $data, User $actor): GitCredential
    {
        $attributes = [
            'name' => $data->name,
            'host' => $data->host,
            'kind' => $data->kind,
            'username' => $data->kind === GitCredentialKindEnum::UsernameToken ? $data->username : null,
            'expires_at' => $data->expiresAt,
        ];

        if ($data->secret !== null && $data->secret !== '') {
            $attributes['secret'] = $data->secret;
            $attributes['secret_hint'] = substr($data->secret, -4);
        }

        $credential->forceFill($attributes)->save();

        activity('git-credentials')
            ->causedBy($actor)
            ->performedOn($credential)
            ->withProperties([
                'event' => 'updated',
                'git_credential_id' => $credential->id,
                'organisation_id' => $credential->organisation_id,
                'host' => $credential->host,
                'kind' => $credential->kind->value,
                'secret_replaced' => array_key_exists('secret', $attributes),
            ])
            ->log('Git credential updated');

        return $credential->refresh();
    }

    private function assertKindRules(GitCredentialFormData $data): void
    {
        if ($data->kind === GitCredentialKindEnum::UsernameToken && ($data->username === null || $data->username === '')) {
            throw new InvalidArgumentException('Username and token credentials require a username.');
        }

        if ($data->kind === GitCredentialKindEnum::GithubFineGrained && $data->host !== 'github.com') {
            throw new InvalidArgumentException('GitHub fine-grained tokens may only target github.com.');
        }
    }
}
