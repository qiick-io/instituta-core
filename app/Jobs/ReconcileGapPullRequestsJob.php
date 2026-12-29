<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\ReconcileGapPullRequestsAction;
use App\Models\Source;
use App\Services\GitSourceSyncService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/** Reconciles a bounded page of approved PR links without holding the source sync lock. */
final class ReconcileGapPullRequestsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private const int RECHECK_MINUTES = 15;

    public int $uniqueFor = 300;

    public function __construct(public readonly string $sourceId) {}

    public function uniqueId(): string
    {
        return $this->sourceId;
    }

    public function handle(ReconcileGapPullRequestsAction $reconcile): void
    {
        $source = Source::query()->useWritePdo()->find($this->sourceId);
        $commit = $source?->last_synced_commit;
        if ($source === null || $commit === null || ! Cache::add(
            'gap-pr-poll:'.$source->id.':'.$commit, true, now()->addMinutes(self::RECHECK_MINUTES),
        )) {
            return;
        }

        $reconcile->execute($source, GitSourceSyncService::mirrorPath($source->id), $commit);
    }
}
