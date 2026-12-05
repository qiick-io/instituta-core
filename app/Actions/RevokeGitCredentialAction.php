<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\GitCredential;
use App\Models\User;

/**
 * Deletes a Git credential and clears source links. The audit entry never holds the secret (#492).
 */
final class RevokeGitCredentialAction
{
    public function execute(GitCredential $credential, ?User $actor = null): void
    {
        $credential->sources()->update(['git_credential_id' => null]);

        activity('git-credentials')
            ->causedBy($actor)
            ->performedOn($credential)
            ->withProperties([
                'event' => 'revoked',
                'git_credential_id' => $credential->id,
                'organisation_id' => $credential->organisation_id,
                'host' => $credential->host,
                'kind' => $credential->kind->value,
            ])
            ->log('Git credential revoked');

        $credential->delete();
    }
}
