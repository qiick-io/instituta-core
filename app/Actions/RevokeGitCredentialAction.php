<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\GitCredential;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a Git credential and clears source links. The audit entry never holds the secret (#492).
 */
final class RevokeGitCredentialAction
{
    public function execute(GitCredential $credential, ?User $actor = null): void
    {
        DB::transaction(function () use ($credential, $actor): void {
            Organisation::query()->lockForUpdate()->findOrFail($credential->organisation_id);
            // The organisation lock serialises bindings. Clear the sources before writing the connection.
            $credential->sources()->where('organisation_id', $credential->organisation_id)->update([
                'connection_id' => null,
                'access_mode' => 'connection',
                'ingest_state' => 'paused',
                'content_state' => 'hidden',
                'last_synced_commit' => null,
            ]);
            $current = GitCredential::query()->where('organisation_id', $credential->organisation_id)
                ->lockForUpdate()->find($credential->id);
            if ($current !== null) {
                $this->delete($current, $actor);
            }
        }, attempts: 3);
    }

    private function delete(GitCredential $credential, ?User $actor): void
    {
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
