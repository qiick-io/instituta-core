<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\AgentLesson;
use App\Models\Item;
use App\Models\Proposal;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Groups open lesson drafts about a similar situation for one review session, without a model.
 * Each draft joins by likeness to the oldest draft of a group only, so near matches cannot chain.
 * Drafts that recommend different things about one situation stay together on purpose.
 */
final readonly class AgentLessonDraftGroupService
{
    private const int MAX_GROUP_SIZE = 25;

    private const int MAX_PUBLISHED_MATCHES = 5;

    private const float MIN_OVERLAP = 0.7;

    private const float MIN_OVERLAP_IN_SAME_TASK = 0.5;

    // shortcut: only the newest drafts are compared, index the situation terms if a queue outgrows this.
    private const int MAX_DRAFTS = 500;

    public function __construct(private ProposalQueryService $proposals, private BrainPerimeterQueryService $perimeters, private AgentLessonService $lessons, private AgentLessonCaseService $cases) {}

    /** @return list<AgentLesson> The group that holds this draft, oldest first, or an empty list. */
    public function groupOf(PerimeterData $perimeter, string $proposalId): array
    {
        return array_find($this->groups($perimeter), fn (array $group): bool => in_array($proposalId, array_column($group, 'proposal_id'), true)) ?? [];
    }

    /** @return array<string, int> Number of other similar drafts, by proposal ID. */
    public function similarCounts(PerimeterData $perimeter): array
    {
        $counts = [];
        foreach ($this->groups($perimeter) as $group) {
            foreach ($group as $lesson) {
                $counts[$lesson->proposal_id] = count($group) - 1;
            }
        }

        return $counts;
    }

    /**
     * @param  list<string>|null  $proposalIds
     * @return Collection<int, AgentLesson> Open drafts this reviewer may decide, oldest first.
     */
    public function drafts(PerimeterData $perimeter, ?array $proposalIds = null): Collection
    {
        if ($perimeter->scopeType !== ScopeTypeEnum::Product || $proposalIds === []) {
            return new Collection;
        }

        $drafts = AgentLesson::query()->where('product_id', $perimeter->scopeId)->whereNull('native_revision_id')
            ->when($proposalIds !== null, fn ($query) => $query->whereIn('proposal_id', $proposalIds))
            ->orderByDesc('id')->limit(self::MAX_DRAFTS)->get()->reverse()->values();
        if ($drafts->isEmpty()) {
            return $drafts;
        }

        $open = $this->proposals->forDecision($perimeter)->where('status', ProposalStatusEnum::Open)
            ->where('action', ProposalActionEnum::Create)->whereIn('proposals.id', $drafts->pluck('proposal_id'))->pluck('proposals.id');
        $reviewable = $this->perimeters->restrict(Proposal::query(), $perimeter, BrainResourceRegistryService::REVIEW)
            ->whereIn('proposals.id', $open)->pluck('proposals.id')->flip();

        return $this->lessons->readable($perimeter, $drafts->filter(fn (AgentLesson $lesson): bool => $reviewable->has($lesson->proposal_id))->values())
            ->filter(fn (AgentLesson $lesson): bool => $lesson->evidence === null || $this->lessons->hasReadableEvidence($lesson, $perimeter))
            ->values();
    }

    /** @return list<AgentLesson> Published lessons this draft may repeat, the closest first. */
    public function publishedLike(PerimeterData $perimeter, AgentLesson $draft): array
    {
        if ($draft->outcome_kind !== 'mistake') {
            return [];
        }
        $draftWords = $this->words($draft->situation);
        $overlaps = [];
        $lessons = AgentLesson::query()->where('product_id', $draft->product_id)->where('activity_type', $draft->activity_type)
            ->where('outcome_kind', 'mistake')->whereNotNull('approved_at')
            ->whereNotIn('id', DB::table('agent_lesson_endings')->select('lesson_id'))
            ->lazyByIdDesc(self::MAX_DRAFTS)
            ->filter(function (AgentLesson $lesson) use ($draftWords, &$overlaps): bool {
                $overlaps[$lesson->id] = $this->overlap($this->words($lesson->situation), $draftWords);

                return $overlaps[$lesson->id] >= self::MIN_OVERLAP_IN_SAME_TASK;
            })->collect()->sortByDesc(fn (AgentLesson $lesson): float => $overlaps[$lesson->id]);

        // Check access before the limit, or hidden lessons would push visible ones out of the list.
        return array_values($lessons->lazy()->filter(fn (AgentLesson $lesson): bool => $this->cases->published($perimeter, $lesson->product_id, $lesson->id) !== null)
            ->take(self::MAX_PUBLISHED_MATCHES)->all());
    }

    /** @param list<AgentLesson> $lessons Separate tasks across the drafts. One task reported many times counts once. */
    public function occurrenceCount(PerimeterData $perimeter, array $lessons): int
    {
        return count(array_unique(array_merge(...array_values($this->tasks($perimeter, array_column($lessons, 'id'))))));
    }

    /**
     * @param  list<string>  $lessonIds
     * @return array<string, list<string>> Task records by lesson, limited to those this reviewer may read.
     */
    private function tasks(PerimeterData $perimeter, array $lessonIds): array
    {
        $rows = DB::table('agent_lesson_occurrences')->whereIn('lesson_id', $lessonIds)->get(['lesson_id', 'task_item_id']);
        $readable = $rows->isEmpty() ? new Collection : Item::query()->withinPerimeter($perimeter)
            ->whereIn('items.id', $rows->pluck('task_item_id')->unique())->pluck('items.id')->flip();
        $tasks = [];
        foreach ($rows as $row) {
            if ($readable->has($row->task_item_id)) {
                $tasks[$row->lesson_id][] = $row->task_item_id;
            }
        }

        return $tasks;
    }

    /** @return list<non-empty-list<AgentLesson>> */
    private function groups(PerimeterData $perimeter): array
    {
        $drafts = $this->drafts($perimeter);
        $tasks = $this->tasks($perimeter, array_column($drafts->all(), 'id'));
        $groups = $words = [];
        foreach ($drafts as $draft) {
            $draftWords = $this->words($draft->situation);
            $position = array_find_key($groups, fn (array $group, int $candidate): bool => $group[0]->activity_type === $draft->activity_type
                && count($group) < self::MAX_GROUP_SIZE
                && $this->overlap($words[$candidate], $draftWords) >= (
                    array_intersect($tasks[$group[0]->id] ?? [], $tasks[$draft->id] ?? []) === []
                        ? self::MIN_OVERLAP : self::MIN_OVERLAP_IN_SAME_TASK)) ?? count($groups);
            $groups[$position][] = $draft;
            $words[$position] ??= $draftWords;
        }

        return array_values($groups);
    }

    /** @return list<string> */
    private function words(string $text): array
    {
        // Compare the full words, not the stems recall matches on, so near drafts stay apart. Text made of common words only keeps all its words.
        return AgentLessonRecallService::matchingTerms($text) ?: array_values(array_unique(explode(' ', AgentLessonDraftIntakeService::normalise($text))));
    }

    /**
     * @param  list<string>  $left
     * @param  list<string>  $right
     */
    private function overlap(array $left, array $right): float
    {
        $shared = count(array_intersect($left, $right));

        return $shared / (count($left) + count($right) - $shared);
    }
}
