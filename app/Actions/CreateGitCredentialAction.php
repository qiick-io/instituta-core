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
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Stores a new organisation Git credential with the secret encrypted at rest (#492).
 */
final class CreateGitCredentialAction
{
    public function __construct(
        private readonly GitAllowedHostService $hosts = new GitAllowedHostService,
    ) {}

    public function execute(Organisation $organisation, GitCredentialFormData $data, User $actor, bool $isReadOnly = false): GitCredential
    {
        if ($data->secret === null || $data->secret === '') {
            throw new InvalidArgumentException('A secret is required when creating a Git credential.');
        }

        $this->assertKindRules($data);
        $this->hosts->assertHostAllowed($data->host);

        return DB::transaction(function () use ($organisation, $data, $actor, $isReadOnly): GitCredential {
            Organisation::query()->lockForUpdate()->findOrFail($organisation->id);

            return $this->store($organisation, $data, $actor, $isReadOnly);
        }, attempts: 3);
    }

    private function store(Organisation $organisation, GitCredentialFormData $data, User $actor, bool $isReadOnly): GitCredential
    {
        $credential = GitCredential::query()->create([
            'id' => Str::uuid7()->toString(),
            'organisation_id' => $organisation->id,
            'name' => $data->name,
            'host' => $data->host,
            'kind' => $data->kind,
            'username' => $data->kind === GitCredentialKindEnum::UsernameToken ? $data->username : null,
            'secret' => $data->secret,
            'secret_hint' => substr((string) $data->secret, -4),
            'is_read_only' => $isReadOnly,
            'expires_at' => $data->expiresAt,
            'created_by' => $actor->id,
        ]);

        activity('git-credentials')
            ->causedBy($actor)
            ->performedOn($credential)
            ->withProperties([
                'event' => 'created',
                'git_credential_id' => $credential->id,
                'organisation_id' => $organisation->id,
                'host' => $credential->host,
                'kind' => $credential->kind->value,
                'is_read_only' => $credential->is_read_only,
            ])
            ->log('Git credential created');

        return $credential;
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
