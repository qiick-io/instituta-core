<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\PurgeActivityAction;
use App\Models\Activity;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\Audit\Audit;
use RuntimeException;

/**
 * Activity log retention (Settings → General) over qiick/laravel-audit, which owns the purge, the
 * age floors and the legal holds.
 */
final class ActivityRetentionService
{
    /** The longest age qiick/laravel-audit accepts. */
    public const int MAXIMUM_AGE_DAYS = 365000;

    /** The commands that delete activity: AppServiceProvider applies the saved policy to each. */
    public const array PURGE_COMMANDS = ['audit:prune', 'activitylog:clean'];

    /** Measured on MySQL 8.4 with 50,000 rows, rounded up. */
    private const int SEAL_BYTES_PER_ROW = 2_800;

    /** The three values that decide together what the next purge deletes. */
    public const array KEYS = [
        SettingsRepositoryService::ACTIVITY_RETENTION_DAYS, SettingsRepositoryService::ACTIVITY_KEEP_LATEST, SettingsRepositoryService::ACTIVITY_MAX_ROWS,
    ];

    /** A page waits for the preview, so it stops far earlier than the purge. */
    private const int PREVIEW_SECONDS = 3;

    public function __construct(private readonly SettingsRepositoryService $settings) {}

    /** The ranges of the settings page, without converting between types. */
    public static function isValid(string $key, mixed $value): bool
    {
        return match ($key) {
            SettingsRepositoryService::ACTIVITY_RETENTION_DAYS => is_int($value) && $value >= SettingsRepositoryService::MIN_ACTIVITY_RETENTION_DAYS && $value <= self::MAXIMUM_AGE_DAYS,
            SettingsRepositoryService::ACTIVITY_KEEP_LATEST => is_int($value) && $value >= 0,
            SettingsRepositoryService::ACTIVITY_MAX_ROWS => $value === null || (is_int($value) && $value >= 1),
            default => false,
        };
    }

    /** No entry limit (null) keeps more than any limit. */
    public static function isShorter(mixed $current, mixed $wanted): bool
    {
        return $wanted !== null && ($current === null || $wanted < $current);
    }

    /**
     * What the next purges would delete under these values, counted without deleting.
     *
     * @param  array{activity_retention_days: int, activity_keep_latest: int, activity_max_rows: int|null}  $retention
     * @return array{entries: int, is_at_least: bool, before: string}|null Null when it could not be counted in time.
     */
    public function preview(array $retention): ?array
    {
        $configured = config()->get(['audit.retention', 'audit.prune']);
        $this->usePolicy($retention);
        config(['audit.prune.max_seconds_per_run' => self::PREVIEW_SECONDS, 'audit.prune.statement_timeout_seconds' => self::PREVIEW_SECONDS]);

        try {
            $result = Audit::prune(isDryRun: true);
        } catch (QueryException $failure) {
            // Normally a count that reached the statement timeout.
            report($failure);

            return null;
        } finally {
            config($configured);
        }

        return [
            'entries' => $result->generalRows + $result->securityRows,
            'is_at_least' => $result->hasRemainingWork,
            'before' => now('UTC')->subDays($retention['activity_retention_days'])->toIso8601String(),
        ];
    }

    /**
     * Puts the saved policy in the config the package reads. The maximum age never goes on
     * `audit.retention_days`: raising that floor would leave the entry limit nothing to delete.
     */
    public function applyPolicy(): void
    {
        $this->usePolicy($this->settings->activityRetention());
    }

    /**
     * Key by key: replacing the whole array would drop the other retention settings of config/audit.php.
     *
     * @param  array{activity_retention_days: int, activity_keep_latest: int, activity_max_rows: int|null}  $retention
     */
    private function usePolicy(array $retention): void
    {
        config([
            'audit.retention.keep_latest' => $retention['activity_keep_latest'],
            'audit.retention.max_age_days' => $retention['activity_retention_days'],
            'audit.retention.max_rows' => $retention['activity_max_rows'],
        ]);
    }

    /**
     * @return array{minimumAgeDays: int, securityMinimumAgeDays: int, securityLogNames: list<string>}
     */
    public function floors(): array
    {
        /** @var non-empty-list<string> $securityLogNames */
        $securityLogNames = config()->array('audit.security_log_names');

        return [
            'minimumAgeDays' => Audit::retentionPolicy()->minimumAgeDays,
            'securityMinimumAgeDays' => Audit::retentionPolicy($securityLogNames[0])->minimumAgeDays,
            'securityLogNames' => $securityLogNames,
        ];
    }

    /**
     * The last scheduled purge, from the entry PurgeActivityAction wrote; null before the first.
     *
     * @return array{at: string|null, isSuccessful: bool, deletedRows: int|null, clearedRows: int|null, isOverLimit: bool}|null
     */
    public function lastPurge(): ?array
    {
        $activity = Activity::query()->where('event', PurgeActivityAction::EVENT)->latest('created_at')->latest('id')->first();

        if (! $activity instanceof Activity) {
            return null;
        }

        $deletedRows = $activity->properties?->get('deleted_rows');
        $clearedRows = $activity->properties?->get('cleared_rows');

        return [
            'at' => $activity->created_at?->toIso8601String(),
            'isSuccessful' => $activity->properties?->get('is_successful') === true,
            'deletedRows' => is_int($deletedRows) ? $deletedRows : null,
            'clearedRows' => is_int($clearedRows) ? $clearedRows : null,
            'isOverLimit' => $activity->properties?->get('is_over_limit') === true,
        ];
    }

    /**
     * Whether the purge can run (cache locks, floors, table). The page skips the scan of the stored
     * hashes, which reads the whole log. `audit:check` runs it at every upgrade.
     *
     * @return array{isReady: bool, message: string}
     */
    public function readiness(): array
    {
        $readiness = Audit::readiness();

        return ['isReady' => $readiness->isReady, 'message' => implode(' ', $readiness->problems)];
    }

    /**
     * Every audit:seal rewrites the whole unsealed backlog at once: all rows the first time, or after it was stopped. It must not fill the disk.
     *
     * @throws RuntimeException when it could need more space than the operator allows
     */
    public function assertRoomForSeal(): void
    {
        $table = (new Activity)->getTable();

        // Before the upgrade has added the column, nothing is sealed.
        $rows = DB::table($table)
            ->when(Schema::hasColumn($table, 'content_hash'), static fn (Builder $unsealed) => $unsealed->whereNull('content_hash'))
            ->count();
        $neededMegabytes = (int) ceil($rows * self::SEAL_BYTES_PER_ROW / 1024 ** 2);
        $allowedMegabytes = config()->integer('instituta.activity_retention.seal_max_megabytes');

        if ($neededMegabytes > $allowedMegabytes) {
            throw new RuntimeException("Sealing the {$rows} unsealed activity entries needs about {$neededMegabytes} MB of database space, more than the {$allowedMegabytes} MB allowed. Check the free space of the database, then raise INSTITUTA_ACTIVITY_SEAL_MAX_MB.");
        }
    }
}
