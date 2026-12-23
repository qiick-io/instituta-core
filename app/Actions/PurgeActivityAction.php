<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Activity;
use App\Services\ActivityRetentionService;
use Illuminate\Support\Facades\Log;
use Qiick\Audit\Audit;
use Qiick\Audit\Data\RetentionPurgeResultData;
use Qiick\Audit\Services\RetentionStatementLimitService;
use Throwable;

/**
 * Runs the scheduled purge with the policy of Settings → General and writes its outcome to the
 * activity log, where that page reads the last one.
 */
final class PurgeActivityAction
{
    public const string EVENT = 'activity_purged';

    public function __construct(private readonly ActivityRetentionService $retention) {}

    /** @throws Throwable the reason the purge failed, after the failure is recorded */
    public function execute(): void
    {
        try {
            $this->retention->applyPolicy();
            $result = Audit::prune();
        } catch (Throwable $exception) {
            $this->record(null);

            throw $exception;
        }

        $this->record($result);
    }

    /**
     * Has short limits too, because what blocked the purge can block this entry, and the package only
     * limits its own statements. A failure goes to the application log and, even if that fails too, never replaces the error of the purge.
     */
    private function record(?RetentionPurgeResultData $result): void
    {
        $outcome = [
            'is_successful' => $result !== null,
            'deleted_rows' => $result === null ? null : $result->generalRows + $result->securityRows,
            'cleared_rows' => $result?->clearedContextRows,
            // A run that stopped at its budget has not shown yet that the remaining entries are protected.
            'is_over_limit' => $result !== null && $result->unmetCaps !== [] && ! $result->hasRemainingWork,
            'has_remaining_work' => $result?->hasRemainingWork,
        ];

        try {
            /** @var array{lock_timeout_seconds: int|null, statement_timeout_seconds: int|null} $limits */
            $limits = config()->array('audit.prune');
            $activity = new Activity;
            // No deadline: one entry is written, however long the purge took.
            $statementLimits = new RetentionStatementLimitService($activity->getConnection(), $activity->getTable(), INF, $limits['lock_timeout_seconds'], $limits['statement_timeout_seconds']);
            $statementLimits->run(static fn () => activity()->useLog('default')->event(self::EVENT)->withProperties($outcome)->log('Activity log purged'));
        } catch (Throwable $exception) {
            rescue(static fn () => Log::error('The outcome of the activity purge could not be recorded.', [...$outcome, 'exception' => $exception]), report: false);
        }
    }
}
