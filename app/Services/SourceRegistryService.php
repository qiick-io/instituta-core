<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\SourceAdapterEnum;
use App\Enums\SourceProviderEnum;
use App\Enums\SyncStatusEnum;
use App\Jobs\SyncSourceJob;
use App\Models\Organisation;
use App\Models\Source;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Registers ingest sources (local | git | github) with denylist enforcement.
 */
final class SourceRegistryService
{
    public const int DEFAULT_SYNC_INTERVAL_MINUTES = 15;

    public function __construct(
        private readonly DenylistGuardService $denylist = new DenylistGuardService,
    ) {}

    /** Entry points can queue the first sync after the new source is visible to the worker. */
    public function add(
        Organisation $organisation,
        string $name,
        SourceProviderEnum $provider,
        ?string $remoteUrl = null,
        ?string $localPath = null,
        ?string $ref = 'main',
        ?string $path = null,
        SourceAdapterEnum $adapter = SourceAdapterEnum::Instituta,
        VisibilityEnum $defaultVisibility = VisibilityEnum::Internal,
        bool $isShared = false,
        ScopeTypeEnum $scopeType = ScopeTypeEnum::Organisation,
        ?string $companyId = null,
        ?string $productId = null,
        ?int $syncIntervalMinutes = null,
        ?string $gitCredentialId = null,
        bool $shouldQueueInitialSync = false,
    ): Source {
        if ($provider === SourceProviderEnum::Native) {
            throw new InvalidArgumentException('Native stores are provisioned with their scope.');
        }

        // $syncIntervalMinutes: null = provider default, 0 = no scheduled sync.
        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('Source name is required.');
        }

        $remoteUrl = $this->nullableTrim($remoteUrl);
        $localPath = $this->nullableTrim($localPath);
        $path = $this->nullableTrim($path);
        $ref = $this->nullableTrim($ref);

        $this->denylist->assertAllowed($name, $remoteUrl, $localPath);

        $paths = app(SourcePathService::class);
        if ($provider === SourceProviderEnum::Local) {
            $localPath = $paths->root($localPath);
            $paths->subdirectory($localPath, $path);
            $this->denylist->assertAllowed($name, $remoteUrl, $localPath);
        } else {
            $paths->assertNetworkRemote($remoteUrl);
        }

        $connectionId = $provider === SourceProviderEnum::Local ? null : $gitCredentialId;
        $attributes = [
            'organisation_id' => $organisation->id,
            'company_id' => $companyId,
            'product_id' => $productId,
            'connection_id' => $connectionId,
            'access_mode' => $provider === SourceProviderEnum::Local ? 'local' : ($connectionId === null ? 'anonymous' : 'connection'),
            'scope_type' => $scopeType,
            'name' => $name,
            'provider' => $provider,
            'remote_url' => $remoteUrl,
            'local_path' => $localPath,
            'sync_interval_minutes' => match (true) {
                $syncIntervalMinutes === null => self::defaultSyncIntervalFor($provider),
                $syncIntervalMinutes <= 0 => null,
                default => $syncIntervalMinutes,
            },
            'ref' => $ref,
            'path' => $path,
            'adapter' => $adapter,
            'default_visibility' => $defaultVisibility,
            'is_shared' => $isShared,
            'sync_status' => $shouldQueueInitialSync ? SyncStatusEnum::Queued : SyncStatusEnum::Idle,
        ];

        $source = DB::transaction(function () use ($organisation, $remoteUrl, $connectionId, $attributes): Source {
            Organisation::query()->sharedLock()->findOrFail($organisation->id);
            app(SourceCredentialRequirementService::class)->validateBinding($organisation->id, $remoteUrl, $connectionId);

            return Source::query()->create($attributes);
        });

        app(ActivityEventLoggerService::class)->sourceAdded($source);

        if ($shouldQueueInitialSync) {
            SyncSourceJob::dispatch($source->id)->afterCommit();
        }

        return $source;
    }

    private function nullableTrim(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Remote sources are re-synced on a schedule by default (#199). Local folders only
     * sync again on demand unless given an interval.
     */
    public static function defaultSyncIntervalFor(SourceProviderEnum $provider): ?int
    {
        return match ($provider) {
            SourceProviderEnum::Local, SourceProviderEnum::Native => null,
            SourceProviderEnum::Git, SourceProviderEnum::Github => self::DEFAULT_SYNC_INTERVAL_MINUTES,
        };
    }
}
