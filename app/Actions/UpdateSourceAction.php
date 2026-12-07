<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\TrustLevelEnum;
use App\Data\SourceFormData;
use App\Enums\SourceProviderEnum;
use App\Models\Source;
use App\Services\DenylistGuardService;
use App\Services\SourceCredentialRequirementService;
use App\Services\SourcePathService;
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

    public function execute(Source $source, SourceFormData $data): Source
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

        $source->forceFill([
            'name' => $data->name,
            'provider' => $data->provider,
            'remote_url' => $isLocal ? null : $data->remoteUrl,
            'local_path' => $localPath,
            'ref' => $data->ref,
            'path' => $data->path,
            'adapter' => $data->adapter,
            'default_visibility' => $data->defaultVisibility,
            'is_shared' => $data->isShared,
            'sync_interval_minutes' => ($data->syncIntervalMinutes ?? 0) > 0 ? $data->syncIntervalMinutes : null,
            'git_credential_id' => $isLocal ? null : $data->gitCredentialId,
        ]);

        if ($source->isDirty(['provider', 'remote_url', 'local_path', 'ref', 'path', 'adapter'])) {
            $source->forceFill([
                'maximum_trust_level' => TrustLevelEnum::Untrusted,
                'trust_level' => TrustLevelEnum::Untrusted,
                'last_synced_commit' => null,
            ]);
        }

        $source->save();

        return $source;
    }
}
