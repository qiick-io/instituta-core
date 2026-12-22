<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\RecordActivityPurgeAction;
use App\Models\Activity;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\Audit\Audit;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;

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

    public function __construct(private readonly SettingsRepositoryService $settings) {}

    /**
     * Puts the saved policy in the config the package reads. The maximum age goes on each log that
     * has rows, never on `audit.retention_days`: raising that floor would leave the entry limit
     * nothing to delete.
     */
    public function applyPolicy(): void
    {
        $maximumAgeDays = $this->settings->activityRetentionDays();
        $logs = [];

        foreach (Activity::query()->toBase()->distinct()->pluck('log_name') as $logName) {
            $logName = strtolower(trim((string) $logName));

            if ($logName !== '') {
                $logs[$logName] = ['max_age_days' => max($maximumAgeDays, Audit::retentionPolicy($logName)->minimumAgeDays)];
            }
        }

        config(['audit.retention' => [
            'keep_latest' => $this->settings->activityKeepLatest(),
            'max_rows' => $this->settings->activityMaxRows(),
            'logs' => $logs,
        ]]);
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
     * The last scheduled purge, from the entry RecordActivityPurgeAction wrote; null before the first.
     *
     * @return array{at: string|null, isSuccessful: bool, deletedRows: int|null, isOverLimit: bool}|null
     */
    public function lastPurge(): ?array
    {
        $activity = Activity::query()->where('event', RecordActivityPurgeAction::EVENT)->latest('created_at')->latest('id')->first();

        if (! $activity instanceof Activity) {
            return null;
        }

        $deletedRows = $activity->properties?->get('deleted_rows');

        return [
            'at' => $activity->created_at?->toIso8601String(),
            'isSuccessful' => $activity->properties?->get('is_successful') === true,
            'deletedRows' => is_int($deletedRows) ? $deletedRows : null,
            'isOverLimit' => $activity->properties?->get('is_over_limit') === true,
        ];
    }

    /**
     * The result of `audit:check`: whether the purge can run (cache locks, floors, table).
     *
     * @return array{isReady: bool, message: string}
     */
    public function readiness(): array
    {
        $output = new BufferedOutput;

        return [
            'isReady' => Artisan::call('audit:check', [], $output) === 0,
            'message' => trim($output->fetch()),
        ];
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
