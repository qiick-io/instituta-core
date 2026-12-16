<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\GitCredentialFormData;
use App\Enums\GitCredentialKindEnum;
use App\Models\GitCredential;
use App\Models\Organisation;
use App\Models\User;
use App\Services\ResolveGitAuthService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Reuses the read-only connection for the generated host and owner name after an access check. */
final readonly class SaveSourceConnectionAction
{
    public function __construct(
        private CreateGitCredentialAction $createCredential,
        private UpdateGitCredentialAction $updateCredential,
    ) {}

    public function execute(Organisation $organisation, GitCredentialFormData $data, User $actor): GitCredential
    {
        return DB::transaction(function () use ($organisation, $data, $actor): GitCredential {
            // Serialize pastes for this organisation even when no connection exists to lock yet.
            Organisation::query()->lockForUpdate()->findOrFail($organisation->id);
            $matching = GitCredential::query()->where('organisation_id', $organisation->id)
                ->whereHost($data->host)->where('is_read_only', true);
            $isGithub = $data->host === 'github.com';
            $matching = $isGithub
                ? $matching->whereRaw('LOWER(name) = ?', [Str::lower($data->name)])
                : $matching->where('name', $data->name);
            $credential = $matching->orderBy('id')->lockForUpdate()->get()
                ->first(fn (GitCredential $candidate): bool => $isGithub || $candidate->name === $data->name);

            if ($credential === null) {
                return $this->createCredential->execute($organisation, $data, $actor, isReadOnly: true);
            }

            if ($data->secret !== null && $credential->kind === $data->kind
                && $credential->expires_at->getTimestamp() === $data->expiresAt->getTimestamp()) {
                try {
                    $saved = app(ResolveGitAuthService::class)->fromCredential($credential);
                    $username = $data->kind === GitCredentialKindEnum::UsernameToken ? $data->username : 'x-access-token';
                    if (hash_equals($saved->password, $data->secret) && $saved->username === $username) {
                        return $credential;
                    }
                } catch (RuntimeException) {
                    // A verified replacement can repair a connection whose original envelope is unreadable.
                }
            }

            return $this->updateCredential->execute($credential, $data, $actor);
        }, attempts: 3);
    }
}
