<?php

declare(strict_types=1);

namespace App\Actions;

use App\Services\ActivityRetentionService;
use App\Support\DatabaseExceptionLogService;
use Illuminate\Support\Facades\Log;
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

    public function __construct(private readonly ActivityRetentionService $retention) {}

    /** @throws Throwable the reason the purge failed or skipped a damaged chain, after the outcome is recorded */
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

        // Like audit:prune, a run that skipped damaged chains fails after purging the healthy ones.
        if ($result->failedChains !== []) {
            throw new RuntimeException('The activity purge skipped audit chains whose verification failed: '.implode(', ', $result->failedChains).'. Run php artisan audit:verify for findings.');
        }
    }

    /**
     * Has short limits too, because what blocked the purge can block this entry, and the package only
     * limits its own statements. A failure goes to the application log and, even if that fails too, never replaces the error of the purge.
     */
    private function record(?RetentionPurgeResultData $result): void
    {
        $outcome = [
            'is_successful' => $result !== null && $result->failedChains === [],
            'deleted_rows' => $result === null ? null : $result->generalRows + $result->securityRows,
            'cleared_rows' => $result?->clearedContextRows,
            // A run that stopped at its budget has not shown yet that the remaining entries are protected.
            'is_over_limit' => $result !== null && $result->unmetCaps !== [] && ! $result->hasRemainingWork,
            'has_remaining_work' => $result?->hasRemainingWork,
            'failed_chains' => $result?->failedChains,
        ];

        try {
            Audit::withStatementLimits(static fn () => activity()->useLog('default')->event(self::EVENT)->withProperties($outcome)->log('Activity log purged'));
        } catch (Throwable $exception) {
            $cause = DatabaseExceptionLogService::cause($exception);
            $context = $cause === null ? [...$outcome, 'exception' => $exception] : DatabaseExceptionLogService::context($cause);
            rescue(static fn () => Log::error('The outcome of the activity purge could not be recorded.', $context), report: false);
        }
    }
}
