<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\ScopeTypeEnum;
use App\Data\SourceFormData;
use App\Enums\SourceProviderEnum;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\SourcePolicyRequest;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\DenylistGuardService;
use App\Services\SourceCredentialRequirementService;
use App\Services\SourcePathService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Changes a source's settings from the Sources page (#201). The never-ingest denylist is checked
 * again, since the name, path or remote may change. Content is re-read on the next sync.
 *
 * @throws InvalidArgumentException When the provider's location is missing.
 */
final class UpdateSourceAction
{
    public function __construct(
        private readonly DenylistGuardService $denylist = new DenylistGuardService,
    ) {}

    public function execute(Source $source, SourceFormData $data, ?User $actor = null, bool $hasConfirmedCredentialChange = false): Source
    {
        abort_if($source->provider === SourceProviderEnum::Native || $data->provider === SourceProviderEnum::Native, 403);
        $isLocal = $data->provider === SourceProviderEnum::Local;

        if ($isLocal ? $data->localPath === null : $data->remoteUrl === null) {
            throw new InvalidArgumentException($isLocal ? 'Local sources need a local path.' : 'Git and GitHub sources need a remote URL.');
        }

        $this->denylist->assertAllowed($data->name, $data->remoteUrl, $data->localPath);
        $localPath = null;
        $paths = app(SourcePathService::class);

        if ($isLocal) {
            $localPath = $paths->root($data->localPath);
            $paths->subdirectory($localPath, $data->path);
            $this->denylist->assertAllowed($data->name, $data->remoteUrl, $localPath);
        } else {
            $paths->assertNetworkRemote($data->remoteUrl);
            if ($source->remote_url !== $data->remoteUrl || $source->provider !== $data->provider || $source->connection_id !== $data->gitCredentialId) {
                app(SourceCredentialRequirementService::class)->validate($data, $source->organisation_id);
            }
        }

        return DB::transaction(function () use ($source, $data, $isLocal, $localPath, $actor, $hasConfirmedCredentialChange): Source {
            Organisation::query()->sharedLock()->findOrFail($source->organisation_id);
            $current = Source::query()->where('organisation_id', $source->organisation_id)->lockForUpdate()->findOrFail($source->id);
            abort_if($current->provider === SourceProviderEnum::Native, 403);
            $connectionId = $isLocal ? null : $data->gitCredentialId;
            // The identity confirmation compared the form with an earlier read of this row.
            if (! $hasConfirmedCredentialChange && $connectionId !== $current->connection_id) {
                throw ValidationException::withMessages(['git_credential_id' => __('This source changed while you were editing. Reload it and save again.')]);
            }
            $accessMode = match (true) {
                $isLocal => 'local',
                $connectionId !== null => 'connection',
                $current->connection_id === null && $current->remote_url === $data->remoteUrl => $current->access_mode,
                default => 'anonymous',
            };
            if ($connectionId !== $current->connection_id || $data->remoteUrl !== $current->remote_url) {
                app(SourceCredentialRequirementService::class)->validateBinding($current->organisation_id, $data->remoteUrl, $connectionId);
            }
            $previousVisibility = $current->default_visibility;
            $wasShared = $current->is_shared;
            $isShared = $data->isShared ?? $wasShared;
            $changesDisclosure = $previousVisibility !== $data->defaultVisibility || $wasShared !== $isShared;
            if ($changesDisclosure) {
                abort_if($actor === null, 403);
                Gate::forUser($actor)->authorize('update', $current);
                Gate::forUser($actor)->authorize('manageDisclosure', Source::class);
                if ($isShared && $current->scope_type !== ScopeTypeEnum::Company) {
                    throw ValidationException::withMessages(['is_shared' => __('sources.share_company_only')]);
                }
                if ($isShared && ! $wasShared) {
                    app(ResetLegacySourceSharingAction::class)->execute();
                }
            }
            $current->forceFill([
                'name' => $data->name,
                'provider' => $data->provider,
                'remote_url' => $isLocal ? null : $data->remoteUrl,
                'local_path' => $localPath,
                'ref' => $data->ref,
                'path' => $data->path,
                'adapter' => $data->adapter,
                'default_visibility' => $data->defaultVisibility,
                'is_shared' => $isShared,
                'sync_interval_minutes' => ($data->syncIntervalMinutes ?? 0) > 0 ? $data->syncIntervalMinutes : null,
                'connection_id' => $connectionId,
                'access_mode' => $accessMode,
            ]);

            $hasMoved = $current->isDirty(Source::LOCATION_FIELDS);
            if ($hasMoved) {
                app(ResetSourceApprovalsAction::class)->execute($current, $actor);
            } else {
                $current->save();
            }

            if ($changesDisclosure) {
                $reclassified = $previousVisibility === $current->default_visibility
                    ? 0
                    : app(RecapSourceVisibilityAction::class)->execute($current);
                app(ActivityEventLoggerService::class)->sourceDisclosureChanged($current, $previousVisibility, $wasShared, $actor, $reclassified);
            }

            if ($hasMoved) {
                // Pending agent requests were made for the old repository or folder.
                SourcePolicyRequest::invalidate($current);
            }

            return $current;
        }, attempts: 3);
    }
}
