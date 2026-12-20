<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\SourceDatabaseBusyException;
use App\Exceptions\SourceSyncChunkException;
use App\Exceptions\SourceSyncSettingsChangedException;
use App\Models\Source;
use App\Models\VaultVersion;
use Closure;
use Illuminate\Contracts\Database\LostConnectionDetector;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Commits bounded sync work against the source settings used to read the repository. */
final class SourceSyncChunkService
{
    public const int ITEM_LIMIT = 25;

    private const int CONNECTION_ATTEMPTS = 3;

    /** A reconnect can find a commit whose acknowledgement was lost, without replaying its writes.
     *
     * @template TResult
     *
     * @param  Closure(Source): TResult  $write
     * @return TResult
     */
    public function run(Source $source, VaultVersion $vault, string $phase, int $chunk, Closure $write): mixed
    {
        if ($vault->sync_job_id !== null && app(SourceWritePressureService::class)->isUnderPressure()) {
            throw new SourceDatabaseBusyException('The database is busy. The queued source sync will retry.');
        }

        $checkpoint = Str::uuid7()->toString();
        $completed = null;

        for ($attempt = 1; $attempt <= self::CONNECTION_ATTEMPTS; $attempt++) {
            try {
                if ($completed !== null && VaultVersion::query()->useWritePdo()->whereKey($vault->id)->value('sync_checkpoint') === $checkpoint) {
                    return $completed['result'];
                }

                return DB::transaction(function () use ($source, $vault, $checkpoint, $write, &$completed) {
                    $completed = null;
                    $result = SourceSyncBudgetService::run(function () use ($source, $vault, $checkpoint, $write) {
                        $current = $this->lockSource($source);
                        $draft = VaultVersion::query()->whereKey($vault->id)->where('sync_run_id', $vault->sync_run_id);
                        if (! $draft->exists()) {
                            throw new RuntimeException('Another sync took over this source.');
                        }

                        $result = $write($current);
                        $draft->update(['sync_checkpoint' => $checkpoint]);

                        return $result;
                    });
                    $completed = ['result' => $result];

                    return $result;
                }, attempts: 3);
            } catch (Throwable $exception) {
                if ($vault->sync_job_id !== null && app(SourceWritePressureService::class)->isResourceLimit($exception)) {
                    throw new SourceDatabaseBusyException('The database reached a resource limit. The queued source sync will retry.');
                }

                if (! $this->isConnectionLost($exception)) {
                    throw $exception;
                }

                if ($attempt < self::CONNECTION_ATTEMPTS) {
                    Sleep::for($attempt)->seconds();
                }
            }
        }

        throw new SourceSyncChunkException($phase, $chunk);
    }

    public function isConnectionLost(Throwable $exception): bool
    {
        // QueryException can include the repository's SQL bindings in its formatted message.
        return app(LostConnectionDetector::class)->causedByLostConnection($exception->getPrevious() ?? $exception);
    }

    public function lockSource(Source $source): Source
    {
        $current = Source::query()->lockForUpdate()->findOrFail($source->id, [
            'id', ...Source::SCOPE_FIELDS, ...Source::LOCATION_FIELDS, 'connection_id', 'access_mode',
            'personal_data_consent_id', 'maximum_trust_level', 'trust_level', 'default_visibility',
        ]);

        if (Arr::only($source->getAttributes(), Source::LOCATION_FIELDS) !== Arr::only($current->getAttributes(), Source::LOCATION_FIELDS)) {
            throw new SourceSyncSettingsChangedException('Source location changed while preparing the sync.');
        }

        if ($source->only(Source::SCOPE_FIELDS) !== $current->only(Source::SCOPE_FIELDS)) {
            throw new SourceSyncSettingsChangedException('Source scope changed while preparing the sync.');
        }

        if ($source->connection_id !== $current->connection_id || $source->access_mode !== $current->access_mode) {
            throw new SourceSyncSettingsChangedException('Source access changed while preparing the sync.');
        }

        // A fresh grant has a different UUID even if approval was revoked and granted again.
        if ($source->getRawOriginal('personal_data_consent_id') !== $current->getRawOriginal('personal_data_consent_id')) {
            throw new SourceSyncSettingsChangedException('Source personal data approval changed while preparing the sync.');
        }

        if ($source->maximum_trust_level !== $current->maximum_trust_level) {
            throw new SourceSyncSettingsChangedException('Source maximum trust changed while preparing the sync.');
        }

        if ($source->default_visibility !== $current->default_visibility) {
            throw new SourceSyncSettingsChangedException('Source visibility changed while preparing the sync.');
        }

        return $current;
    }
}
