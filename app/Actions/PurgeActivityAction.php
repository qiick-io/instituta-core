<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\McpDatabaseTimeoutException;
use App\Models\Activity;
use App\Services\ActivityRetentionService;
use App\Services\Mcp\McpDatabaseBudgetService;
use Closure;
use Qiick\Audit\Audit;
use Qiick\Audit\Data\RetentionPurgeResultData;
use RuntimeException;
use Throwable;

/**
 * Runs the scheduled purge with the policy of Settings → General and writes its outcome to the
 * activity log, where that page reads the last one.
 */
final class PurgeActivityAction
{
    public const string EVENT = 'activity_purged';

    /** After this, no query on the activity log starts. The package stops by itself at 25 seconds (config/audit.php). */
    private const int DEADLINE_SECONDS = 30;

    /** @param (Closure(): (int|float))|null $monotonicNanoseconds */
    public function __construct(
        private readonly ActivityRetentionService $retention,
        private readonly ?Closure $monotonicNanoseconds = null,
    ) {}

    /** @throws Throwable the reason the purge failed, after the failure is recorded */
    public function execute(): void
    {
        try {
            $result = $this->purge();
        } catch (Throwable $exception) {
            $this->record(null);

            throw McpDatabaseTimeoutException::isDatabaseTimeout($exception)
                ? new RuntimeException('The activity purge stopped at a database time limit. The next run continues.', previous: $exception)
                : $exception;
        }

        $this->record($result);
    }

    /**
     * The scheduler waits for this run. The package checks its time only after a delete, and cannot
     * interrupt a blocked statement, so the database limits of MCP requests bound both.
     */
    private function purge(): RetentionPurgeResultData
    {
        $activity = new Activity;
        // Only the activity log: the package must still be able to release its lock after the deadline.
        $budget = new McpDatabaseBudgetService($this->monotonicNanoseconds, queryStartWindowSeconds: self::DEADLINE_SECONDS, onlyTable: $activity->getTable());
        request()->attributes->set(McpDatabaseBudgetService::REQUEST_ATTRIBUTE, $budget);

        try {
            $budget->limit($activity->getConnection());
            $this->retention->applyPolicy();

            return Audit::prune();
        } finally {
            request()->attributes->remove(McpDatabaseBudgetService::REQUEST_ATTRIBUTE);
            $budget->restore();
        }
    }

    private function record(?RetentionPurgeResultData $result): void
    {
        activity()
            ->useLog('default')
            ->event(self::EVENT)
            ->withProperties([
                'is_successful' => $result !== null,
                'deleted_rows' => $result === null ? null : $result->generalRows + $result->securityRows,
                // A run that stopped at its budget has not shown yet that the remaining entries are protected.
                'is_over_limit' => $result !== null && $result->unmetCaps !== [] && ! $result->hasRemainingWork,
                'has_remaining_work' => $result?->hasRemainingWork,
            ])
            ->log('Activity log purged');
    }
}
