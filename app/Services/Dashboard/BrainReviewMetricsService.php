<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Data\StatsPeriodData;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Services\AgentLessonCaseService;
use App\Services\AgentLessonService;
use App\Services\GapReportQueryService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\ProposalQueryService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Gaps, reviews and lessons of the period, read from their own indexed records. Gaps and reviews are
 * for owners, like their pages. No number says who reported, wrote or decided.
 */
final readonly class BrainReviewMetricsService
{
    private const int PROPOSAL_BATCH = 500;

    private const int SECONDS_PER_HOUR = 3600;

    public function __construct(
        private GapReportQueryService $gaps,
        private ProposalQueryService $proposals,
        private BrainActivityMetricsService $activity,
        private PerimeterScopeColumnsService $scopeColumns,
        private AgentLessonCaseService $lessonCases,
    ) {}

    /**
     * Medians are null without a closed gap. A gap is fixed when its change is live, not when a
     * proposal is opened. Hours keep one decimal.
     *
     * @return array{open: int, kinds: list<array{kind: string, open: int, found: int, dismissed: int, answered: int, fixed: int, decision_hours: float|null, fix_hours: float|null}>}|null
     */
    public function gaps(PerimeterData $perimeter, StatsPeriodData $period, ?string $productId): ?array
    {
        if ($perimeter->role !== RoleEnum::Owner) {
            return null;
        }

        $since = CarbonImmutable::parse($period->from, 'UTC');
        $gaps = $this->gaps->datesSince($perimeter, $since, $productId);
        $fixedAt = $this->fixDates($gaps->pluck('proposal_id')->filter()->unique()->values());
        $kinds = [];
        foreach (GapReportKindEnum::cases() as $kind) {
            $ofKind = $gaps->where('kind', $kind->value);
            $decided = $ofKind->filter(static fn (\stdClass $gap): bool => $gap->decided_at !== null && $since->lte($gap->decided_at));
            $fixSeconds = $ofKind->map(static function (\stdClass $gap) use ($fixedAt, $since): ?int {
                $fixed = $gap->status === GapReportStatusEnum::Resolved->value ? $gap->decided_at : ($fixedAt[$gap->proposal_id] ?? null);

                return $fixed !== null && $since->lte($fixed) ? self::seconds($gap->created_at, $fixed) : null;
            })->filter(static fn (?int $seconds): bool => $seconds !== null);
            $kinds[] = [
                'kind' => $kind->value,
                'open' => $ofKind->where('status', GapReportStatusEnum::Open->value)->count(),
                'found' => $ofKind->filter(static fn (\stdClass $gap): bool => $since->lte($gap->created_at))->count(),
                'dismissed' => $decided->where('status', GapReportStatusEnum::Dismissed->value)->count(),
                'answered' => $decided->where('status', GapReportStatusEnum::Answered->value)->count(),
                'fixed' => $fixSeconds->count(),
                'decision_hours' => $this->medianHours($decided->map(static fn (\stdClass $gap): int => self::seconds($gap->created_at, $gap->decided_at))),
                'fix_hours' => $this->medianHours($fixSeconds),
            ];
        }

        return ['open' => array_sum(array_column($kinds, 'open')), 'kinds' => $kinds];
    }

    /**
     * Changes published without a review cost no review, so they are left out.
     *
     * @return array{open: int, kinds: list<array{kind: string, open: int, median_age_hours: float|null, oldest_age_hours: float|null, decided: int, rejected: int, rejection_rate: float|null, decision_hours: float|null}>}|null
     */
    public function reviews(PerimeterData $perimeter, StatsPeriodData $period, ?string $productId): ?array
    {
        if ($perimeter->role !== RoleEnum::Owner) {
            return null;
        }

        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $entries = $this->proposals->forDecision($perimeter)
            ->where(static fn ($relevant) => $relevant->where('status', ProposalStatusEnum::Open)->orWhere('decided_at', '>=', $period->from))
            ->where(static fn ($reviewed) => $reviewed->whereNull('publication_method')->orWhere('publication_method', '<>', 'direct'))
            ->when($productId !== null, static fn ($query) => $query->where(static fn ($ofProduct) => $ofProduct->where('product_id', $productId)
                ->orWhereIn('source_id', DB::table('sources')->where('product_id', $productId)->select('id'))))
            ->toBase()->get(['path', 'status', 'created_at', 'decided_at']);
        $isLesson = static fn (\stdClass $entry): bool => AgentLessonService::isReservedPath($entry->path);

        $kinds = [];
        foreach (['change' => $entries->reject($isLesson), 'lesson' => $entries->filter($isLesson)] as $kind => $ofKind) {
            $open = $ofKind->where('status', ProposalStatusEnum::Open->value);
            $decided = $ofKind->where('status', '<>', ProposalStatusEnum::Open->value);
            $ages = $open->map(static fn (\stdClass $entry): int => self::seconds($entry->created_at, $now));
            $rejected = $decided->where('status', ProposalStatusEnum::Rejected->value)->count();
            $kinds[] = [
                'kind' => $kind,
                'open' => $open->count(),
                'median_age_hours' => $this->medianHours($ages),
                'oldest_age_hours' => $this->medianHours($ages->sortDesc()->take(1)),
                'decided' => $decided->count(),
                'rejected' => $rejected,
                'rejection_rate' => BrainUsageMetricsService::rate($rejected, $decided->count(), $decided->count()),
                'decision_hours' => $this->medianHours($decided->map(static fn (\stdClass $entry): int => self::seconds($entry->created_at, $entry->decided_at))),
            ];
        }

        return ['open' => array_sum(array_column($kinds, 'open')), 'kinds' => $kinds];
    }

    /**
     * Lessons the viewer can read, by activity: the item, the task record behind it and its pinned evidence.
     *
     * @return list<array{activity: string, active: int, expired: int, suspended: int, mistake_deliveries: int, success_deliveries: int}>
     */
    public function lessons(PerimeterData $perimeter, StatsPeriodData $period, ?string $productId): array
    {
        [$organisationId, , $scopeProductId] = $this->scopeColumns->columnsFor($perimeter);
        $lessons = DB::table('agent_lessons')->where('organisation_id', $organisationId)->whereNotNull('item_id')
            ->when($productId ?? $scopeProductId, static fn ($query, string $id) => $query->where('product_id', $id))
            ->leftJoin('agent_lesson_endings', 'agent_lesson_endings.lesson_id', '=', 'agent_lessons.id')
            ->get(['item_id', 'activity_type', 'outcome_kind', 'expires_at', 'suspended_at', 'ended_at']);
        $visible = $lessons->isEmpty() ? [] : $this->activity->visibleItems($perimeter);
        $lessons = $lessons->filter(static fn (\stdClass $lesson): bool => isset($visible[$lesson->item_id]));
        // shortcut: the evidence is checked lesson by lesson, batch it when a scope holds hundreds of lessons.
        $hidden = array_flip($this->lessonCases->hiddenItemIds($perimeter, array_values($lessons->pluck('item_id')->all())));
        $deliveries = $this->activity->deliveries($perimeter, $period, array_values($lessons->pluck('item_id')->all()));
        $now = CarbonImmutable::now('UTC');
        $since = CarbonImmutable::parse($period->from, 'UTC');

        return array_values($lessons->reject(static fn (\stdClass $lesson): bool => isset($hidden[$lesson->item_id]))
            ->groupBy('activity_type')->sortKeys()
            ->map(static function (Collection $ofActivity, string $activity) use ($deliveries, $now, $since): array {
                $delivered = static fn (string $outcome): int => (int) $ofActivity->where('outcome_kind', $outcome)
                    ->sum(static fn (\stdClass $lesson): int => $deliveries[$lesson->item_id] ?? 0);
                // One lesson has one state: a suspension outlasts the expiry date. A closed lesson has left all three.
                $open = $ofActivity->whereNull('ended_at');
                $running = $open->whereNull('suspended_at');
                $isExpired = static fn (\stdClass $lesson): bool => $now->gte($lesson->expires_at);

                return [
                    'activity' => $activity,
                    'active' => $running->reject($isExpired)->count(),
                    'expired' => $running->filter($isExpired)->filter(static fn (\stdClass $lesson): bool => $since->lte($lesson->expires_at))->count(),
                    'suspended' => $open->whereNotNull('suspended_at')->filter(static fn (\stdClass $lesson): bool => $since->lte($lesson->suspended_at))->count(),
                    'mistake_deliveries' => $delivered('mistake'),
                    'success_deliveries' => $delivered('success'),
                ];
            })->all());
    }

    /**
     * @param  Collection<int, string>  $proposalIds
     * @return array<string, string>
     */
    private function fixDates(Collection $proposalIds): array
    {
        $dates = [];
        foreach ($proposalIds->chunk(self::PROPOSAL_BATCH) as $batch) {
            foreach (DB::table('proposals')->whereIn('id', $batch)->where('status', ProposalStatusEnum::Accepted->value)
                ->get(['id', 'materialisation_status', 'decided_at', 'merged_at']) as $proposal) {
                // A native change is live once applied. A Git change is live once a sync has seen it.
                $date = $proposal->materialisation_status === ProposalMaterialisationStatusEnum::Applied->value ? $proposal->decided_at : $proposal->merged_at;
                if ($date !== null) {
                    $dates[$proposal->id] = $date;
                }
            }
        }

        return $dates;
    }

    private static function seconds(string $from, string $to): int
    {
        return CarbonImmutable::parse($to, 'UTC')->getTimestamp() - CarbonImmutable::parse($from, 'UTC')->getTimestamp();
    }

    /** @param Collection<int, int> $seconds */
    private function medianHours(Collection $seconds): ?float
    {
        $median = $seconds->median();

        return $median === null ? null : round($median / self::SECONDS_PER_HOUR, 1);
    }
}
