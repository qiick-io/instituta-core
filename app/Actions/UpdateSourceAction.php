<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Data\SourceFormData;
use App\Enums\SourceProviderEnum;
use App\Models\Source;
use App\Models\SourcePolicyRequest;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\DenylistGuardService;
use App\Services\LocalSourceSnapshotService;
use App\Services\SourceCredentialRequirementService;
use App\Services\SourcePathService;
use App\Services\SourceTrustService;
use Illuminate\Support\Arr;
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

    public function execute(Source $source, SourceFormData $data, ?User $actor = null): Source
    {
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
            if ($source->remote_url !== $data->remoteUrl || $source->provider !== $data->provider || $source->git_credential_id !== $data->gitCredentialId) {
                app(SourceCredentialRequirementService::class)->validate($data, $source->organisation_id);
            }
        }

        return DB::transaction(function () use ($source, $data, $isLocal, $localPath, $actor): Source {
            $current = Source::query()->lockForUpdate()->findOrFail($source->id);
            $previous = $current->maximum_trust_level;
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
                'git_credential_id' => $isLocal ? null : $data->gitCredentialId,
            ]);

            $hasMoved = $current->isDirty(Source::LOCATION_FIELDS);
            $hadPersonalDataConsent = $current->personal_data_consent_id !== null;

            if ($hasMoved) {
                app(LocalSourceSnapshotService::class)->forget($current->id);
                $report = $current->last_sync_report;
                $current->forceFill([
                    'maximum_trust_level' => TrustLevelEnum::Untrusted,
                    'trust_level' => TrustLevelEnum::Untrusted,
                    'personal_data_consent_id' => null,
                    'last_sync_report' => $report === null ? null : Arr::except($report, [Source::DECLARED_TRUST_REPORT_KEY]),
                    'last_synced_commit' => null,
                ]);
            }

            $current->save();
            if ($changesDisclosure) {
                app(ActivityEventLoggerService::class)->sourceDisclosureChanged($current, $previousVisibility, $wasShared, $actor);
            }

            if ($hasMoved) {
                // Pending agent requests were made for the old repository or folder.
                SourcePolicyRequest::invalidate($current);
            }

            if ($hasMoved && $previous !== TrustLevelEnum::Untrusted) {
                app(SourceTrustService::class)->recordCeilingChange($current, $previous, $actor);
            }

            if ($hasMoved && $hadPersonalDataConsent) {
                app(ActivityEventLoggerService::class)->sourcePersonalDataChanged($current, true, $actor);
            }

            return $current;
        }, attempts: 3);
    }
}
