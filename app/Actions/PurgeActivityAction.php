<?php

declare(strict_types=1);

namespace App\Actions;

use App\Services\ActivityRetentionService;
use Qiick\Audit\Audit;
use Qiick\Audit\Data\RetentionPurgeResultData;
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
