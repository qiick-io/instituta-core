<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Activity;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Command\Command;
use Throwable;

/** Connects the activity retention settings to laravel-audit, which reads its policy from config. */
final class ActivityRetentionService
{
    public function __construct(private readonly SettingsRepositoryService $settings) {}

    /** Sets the saved policy for this process. The package's minimum ages stay as configured. */
    public function applyPolicy(): void
    {
        $maximumAge = $this->settings->activityRetentionDays();
        $securityLogs = (array) config('audit.security_log_names');
        $logs = [];

        // A longer age is set per log: raising audit.retention_days would raise the minimum age too,
        // and the entry limit could then never delete anything.
        foreach (Activity::query()->distinct()->pluck('log_name') as $storedName) {
            $logName = strtolower(trim((string) $storedName));

            if ($logName !== '') {
                $minimumAge = in_array($logName, $securityLogs, true) ? $this->securityMinimumDays() : $this->minimumDays();
                $logs[$logName] = ['max_age_days' => max($maximumAge, $minimumAge)];
            }
        }

        config(['audit.retention' => [
            'keep_latest' => $this->settings->activityKeepLatest(),
            'max_rows' => $this->settings->activityMaxEntries(),
            'logs' => $logs,
        ]]);
    }

    /**
     * @return array{minimum_days: int, security_minimum_days: int, last_purge: array{at: string, is_successful: bool, deleted: int, excess: int}|null}
     */
    public function status(): array
    {
        /** @var array{at: string, is_successful: bool, deleted: int, excess: int}|array{} $lastPurge */
        $lastPurge = $this->settings->all()[SettingsRepositoryService::ACTIVITY_LAST_PURGE];

        return [
            'minimum_days' => $this->minimumDays(),
            'security_minimum_days' => $this->securityMinimumDays(),
            'last_purge' => $lastPurge === [] ? null : $lastPurge,
        ];
    }

    /** @return array{is_ready: bool, message: string|null} what audit:check reports for the saved policy */
    public function readiness(): array
    {
        try {
            $this->applyPolicy();
            $isReady = Artisan::call('audit:check') === Command::SUCCESS;

            return ['is_ready' => $isReady, 'message' => $isReady ? null : trim(Artisan::output())];
        } catch (Throwable $exception) {
            report($exception);

            return ['is_ready' => false, 'message' => null];
        }
    }

    private function minimumDays(): int
    {
        return (int) config('audit.retention_days');
    }

    private function securityMinimumDays(): int
    {
        return (int) config('audit.security_retention_days');
    }
}
