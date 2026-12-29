<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\GapReportStatusEnum;
use App\Models\GapReport;
use App\Models\Source;
use App\Services\ActivityEventLoggerService;
use App\Services\GapPullRequestService;
use App\Services\GitSourceSyncService;
use Illuminate\Support\Facades\DB;

/** Closes approved PR links when a successful source sync contains the GitHub merge commit. */
final readonly class ReconcileGapPullRequestsAction
{
    public function __construct(
        private GapPullRequestService $pullRequests,
        private GitSourceSyncService $git,
        private ActivityEventLoggerService $activity,
    ) {}

    public function execute(Source $source, string $mirror, string $commit): void
    {
        $seen = [];
        $gaps = GapReport::query()->useWritePdo()->where('organisation_id', $source->organisation_id)
            ->where('resolution_source_id', $source->id)->where('status', GapReportStatusEnum::Open);

        foreach ($gaps->lazyById() as $gap) {
            $url = $gap->resolution['pr_url'] ?? '';
            $pull = $this->pullRequests->match($source, $url);
            if ($pull === null) {
                continue;
            }

            if (! array_key_exists($pull['number'], $seen)) {
                $merged = $this->pullRequests->mergedCommit($source, $pull);
                $seen[$pull['number']] = $merged !== null && ($merged === $commit || $this->git->hasAncestor($mirror, $merged, $commit));
            }
            if ($seen[$pull['number']]) {
                $this->close($gap, $source, $url, $commit);
            }
        }
    }

    /** A later review decision or a changed source can win while GitHub is responding. */
    private function close(GapReport $gap, Source $source, string $url, string $commit): void
    {
        DB::transaction(function () use ($gap, $source, $url, $commit): void {
            $liveSource = Source::query()->lockForUpdate()->find($source->id);
            $current = GapReport::query()->lockForUpdate()->find($gap->id);
            if ($liveSource === null || $liveSource->last_synced_commit !== $commit || $liveSource->remote_url !== $source->remote_url
                || $current === null || $current->status !== GapReportStatusEnum::Open || $current->resolution_source_id !== $liveSource->id
                || ($current->resolution['pr_url'] ?? null) !== $url) {
                return;
            }

            $current->forceFill(['status' => GapReportStatusEnum::Resolved, 'decided_at' => now()])->save();
            $this->activity->gapReport('linked_pr_merged', $current, null, [
                'organisation_id' => $current->organisation_id,
                'gap_report_id' => $current->id,
                'source_id' => $source->id,
            ]);
        }, attempts: 3);
    }
}
