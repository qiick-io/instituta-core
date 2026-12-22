<?php

declare(strict_types=1);

namespace App\Actions;

/**
 * Writes the outcome of a scheduled `audit:prune` to the activity log, where Settings → General
 * reads the last one. The command prints its counts and has no event for them.
 */
final class RecordActivityPurgeAction
{
    public const string EVENT = 'activity_purged';

    public function execute(bool $isSuccessful, string $output): void
    {
        $hasCounts = preg_match('/Purged (\d+) general rows and (\d+) security rows/', $output, $counts) === 1;

        activity()
            ->useLog('default')
            ->event(self::EVENT)
            ->withProperties([
                'is_successful' => $isSuccessful,
                'deleted_rows' => $hasCounts ? (int) $counts[1] + (int) $counts[2] : null,
                'is_over_limit' => str_contains($output, 'above its cap'),
            ])
            ->log('Activity log purged');
    }
}
