<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\GapReportStatusEnum;
use App\Models\GapReport;
use App\Models\Source;
use App\Services\ActivityEventLoggerService;
use App\Services\GapPullRequestService;
use App\Services\GitSourceSyncService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Closes approved PR links when a successful source sync contains the GitHub merge commit. */
final readonly class ReconcileGapPullRequestsAction
{
    public const int MAX_PULLS_PER_PASS = 6;

    private const int MAX_GAPS_PER_PASS = 100;

    private const int ANCESTRY_TIMEOUT_SECONDS = 5;

    public function __construct(
        private GapPullRequestService $pullRequests,
        private GitSourceSyncService $git,
        private ActivityEventLoggerService $activity,
    ) {}

    public function execute(Source $source, string $mirror, string $commit): void
    {
        $seen = [];
        $cursorKey = 'gap-pr-cursor:'.$source->id;
        $cursor = Cache::get($cursorKey);
        $gaps = GapReport::query()->useWritePdo()->where('organisation_id', $source->organisation_id)
            ->where('resolution_source_id', $source->id)->where('status', GapReportStatusEnum::Open);
        $page = $gaps->when(is_string($cursor), static fn ($query) => $query->where('id', '>', $cursor))
            ->orderBy('id')->limit(self::MAX_GAPS_PER_PASS + 1)->get();
        $last = null;

        foreach ($page->take(self::MAX_GAPS_PER_PASS) as $gap) {
            $url = $gap->resolution['pr_url'] ?? '';
            $pull = $this->pullRequests->match($source, $url);
            if ($pull === null) {
                $last = $gap->id;

                continue;
            }

            if (! array_key_exists($pull['number'], $seen)) {
                if (count($seen) >= self::MAX_PULLS_PER_PASS) {
                    break;
                }

                $outcome = $this->pullRequests->outcome($source, $pull);
                $merged = $outcome['commit'] ?? null;
                // git merge-base only reads the local mirror, so it can run outside the sync lock.
                // A missing object or failed check leaves the gap linked for the next pass.
                $seen[$pull['number']] = match (true) {
                    ($outcome['is_closed_without_merge'] ?? false) => 'unlinked',
                    $merged !== null && ($merged === $commit || $this->git->hasAncestor($mirror, $merged, $commit, self::ANCESTRY_TIMEOUT_SECONDS)) => 'merged',
                    default => null,
                };
            }
            $result = $seen[$pull['number']];
            if ($result !== null) {
                $this->settle($gap, $source, $url, $commit, $result === 'merged');
            }
            $last = $gap->id;
        }

        if ($last === $page->last()?->id) {
            Cache::forget($cursorKey);
        } else {
            Cache::put($cursorKey, $last, now()->addDay());
        }
    }

    /** A later review decision or a changed source can win while GitHub is responding. */
    private function settle(GapReport $gap, Source $source, string $url, string $commit, bool $hasMerged): void
    {
        DB::transaction(function () use ($gap, $source, $url, $commit, $hasMerged): void {
            $liveSource = Source::query()->lockForUpdate()->find($source->id);
            $current = GapReport::query()->lockForUpdate()->find($gap->id);
            if ($liveSource === null || $liveSource->last_synced_commit !== $commit || $liveSource->remote_url !== $source->remote_url
                || $current === null || $current->status !== GapReportStatusEnum::Open || $current->resolution_source_id !== $liveSource->id
                || ($current->resolution['pr_url'] ?? null) !== $url) {
                return;
            }

            $current->forceFill($hasMerged
                ? ['status' => GapReportStatusEnum::Resolved, 'decided_at' => now()]
                : ['resolution' => null, 'resolution_source_id' => null, 'decided_by_user_id' => null])->save();
            $this->activity->gapReport($hasMerged ? 'linked_pr_merged' : 'linked_pr_closed', $current, null, [
                'organisation_id' => $current->organisation_id,
                'gap_report_id' => $current->id,
                'source_id' => $source->id,
            ]);
        }, attempts: 3);
    }
}
