<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Enums\AgentLessonOutcomeEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\AgentLesson;
use App\Models\Item;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds published lessons that have proved enough to end: as a fix of the cause, or as a rule. It only
 * reads. The person who closes a lesson still checks the better result, and the closing checks it all again.
 *
 * @phpstan-type TaskRecord array{item_id: string, title: string}
 * @phpstan-type ReadyLesson array{lesson: AgentLesson, product_name: string, evidence: list<TaskRecord>, cases: list<TaskRecord>, better_results: list<TaskRecord>, repeats: int, new_mistakes: int, deliveries: int}
 */
final readonly class AgentLessonReadinessService
{
    /** The oldest approvals first. Closing one makes room for the next. */
    public const int MAX_LISTED = 25;

    public function __construct(
        private AgentLessonService $lessons,
        private AgentLessonCaseService $cases,
        private AgentLessonEndingService $endings,
        private NativePublishingPolicyService $publishing,
        private ProposalQueryService $proposals,
        private BrainPerimeterQueryService $perimeters,
        private PerimeterScopeColumnsService $scopeColumns,
        private ProposalTextScanService $scan,
    ) {}

    /**
     * What this reader may see of each ready lesson. Records they cannot read count for nothing.
     *
     * @param  User  $reviewer  Who would close it. With another eligible reviewer, two operators are needed.
     * @param  list<string>|null  $lessonIds  Only these lessons, however many others are ready.
     * @param  int|null  $limit  Counts ready lessons only, so one that is not ready never takes a place.
     * @return array<string, ReadyLesson> By proposal ID.
     */
    public function ready(PerimeterData $perimeter, User $reviewer, ?array $lessonIds = null, ?int $limit = self::MAX_LISTED): array
    {
        $lessons = $perimeter->role === RoleEnum::Guest ? new Collection : $this->candidates($perimeter, $lessonIds);
        $cases = $lessons->isEmpty() ? new Collection : $this->cases->rowsOf(array_values($lessons->map(static fn (AgentLesson $lesson): string => $lesson->id)->all()));
        $lessons = $lessons->filter(static fn (AgentLesson $lesson): bool => count($cases->get($lesson->id) ?? []) >= AgentLessonEndingService::MIN_CASES);
        if ($lessons->isEmpty()) {
            return [];
        }

        $entries = $this->entries($perimeter, array_values($lessons->map(static fn (AgentLesson $lesson): string => $lesson->proposal_id)->all()));
        $lessons = $this->lessons->readable($perimeter, $lessons->filter(static function (AgentLesson $lesson) use ($entries): bool {
            $entry = $entries->get($lesson->proposal_id);

            return $entry !== null && $lesson->isPublishedBy($entry);
        })->values());
        $evidence = $this->lessons->readableEvidence($perimeter, $lessons);
        $lessons = $lessons->filter(static fn (AgentLesson $lesson): bool => isset($evidence[$lesson->id]));

        $operators = $lessons->isEmpty() ? new Collection : $this->cases->operators($lessons->firstOrFail()->organisation_id);
        $ready = [];
        $isEnabled = [];
        $hasColleague = [];
        foreach ($lessons->chunk(self::MAX_LISTED) as $page) {
            $outcomes = DB::table('agent_lesson_outcomes')->useWritePdo()->whereIn('lesson_id', $page->pluck('id'))
                ->get(['lesson_id', 'task_item_id', 'outcome'])->groupBy('lesson_id');
            $titles = Item::query()->withinPerimeter($perimeter)
                ->whereIn('items.id', $cases->only($page->pluck('id')->all())->flatten(1)->concat($outcomes->flatten(1))->pluck('task_item_id')->unique()->values())
                ->pluck('items.title', 'items.id');
            $deliveries = DB::table('brain_item_days')->whereIn('item_id', $page->pluck('item_id'))->groupBy('item_id')
                ->selectRaw('item_id, sum(lesson_deliveries) as total')->pluck('total', 'item_id');
            $products = Product::query()->whereKey($page->pluck('product_id')->unique()->values())->pluck('name', 'id');
            $sources = Source::query()->useWritePdo()->whereKey($page->pluck('source_id')->unique()->values())->get()->keyBy('id');

            foreach ($page as $lesson) {
                $readable = static fn (Collection $rows): Collection => $rows->filter(static fn (\stdClass $row): bool => $titles->has($row->task_item_id))->values();
                $own = $readable($cases->get($lesson->id) ?? new Collection);
                $reported = $readable($outcomes->get($lesson->id) ?? new Collection);
                $better = $reported->where('outcome', AgentLessonOutcomeEnum::Helped->value)->values();
                $source = $sources->get($lesson->source_id);
                $entry = $entries->get($lesson->proposal_id);
                if ($source === null || $entry === null || $own->count() < AgentLessonEndingService::MIN_CASES || $better->isEmpty()
                    || ! ($isEnabled[$lesson->product_id] ??= $this->endings->isEnabled($lesson))
                    || ($this->cases->operatorCount($lesson, $own, $operators) < AgentLessonEndingService::MIN_OPERATORS
                        // All lessons of a store share its folder and default visibility, so one answer covers them.
                        && ($hasColleague[$source->id] ??= $this->publishing->hasAlternativeReviewer($reviewer, $entry, $source, null, null)))) {
                    continue;
                }

                $records = fn (Collection $rows): array => array_values($rows->map(fn (\stdClass $row): array => [
                    'item_id' => (string) $row->task_item_id, 'title' => $this->scan->visible((string) $titles->get($row->task_item_id)),
                ])->all());
                $ready[$lesson->proposal_id] = [
                    'lesson' => $lesson,
                    'product_name' => $this->scan->visible((string) $products->get($lesson->product_id)),
                    'evidence' => array_map(fn (array $record): array => ['item_id' => $record['item_id'], 'title' => $this->scan->visible($record['title'])], $evidence[$lesson->id]),
                    'cases' => $records($own),
                    'better_results' => $records($better),
                    'repeats' => $reported->where('outcome', AgentLessonOutcomeEnum::Repeated->value)->count(),
                    'new_mistakes' => $reported->where('outcome', AgentLessonOutcomeEnum::NewMistake->value)->count(),
                    'deliveries' => (int) $deliveries->get($lesson->item_id),
                ];
                if (count($ready) === $limit) {
                    return $ready;
                }
            }
        }

        return $ready;
    }

    /**
     * Open lessons with a reported better result. Few, because an ending removes them.
     *
     * @param  list<string>|null  $lessonIds
     * @return Collection<int, AgentLesson>
     */
    private function candidates(PerimeterData $perimeter, ?array $lessonIds): Collection
    {
        [$organisationId, , $productId] = $this->scopeColumns->columnsFor($perimeter);

        return AgentLesson::query()->useWritePdo()->where('organisation_id', $organisationId)
            ->when($lessonIds !== null, static fn ($lessons) => $lessons->whereKey($lessonIds ?? []))
            ->when($productId !== null, static fn ($lessons) => $lessons->where('product_id', $productId))
            ->whereNotNull('native_revision_id')->whereNotNull('approved_at')
            ->whereNull('suspended_at')->where('expires_at', '>', now('UTC'))
            ->whereNotExists(DB::table('agent_lesson_endings')->whereColumn('agent_lesson_endings.lesson_id', 'agent_lessons.id'))
            ->whereExists(DB::table('agent_lesson_outcomes')->whereColumn('agent_lesson_outcomes.lesson_id', 'agent_lessons.id')
                ->where('outcome', AgentLessonOutcomeEnum::Helped->value))
            ->orderBy('approved_at')->orderBy('id')->get()->toBase();
    }

    /**
     * A person sees the lessons they could close. A credential closes nothing, so it needs only read access.
     *
     * @param  list<string>  $proposalIds
     * @return Collection<string, Proposal>
     */
    private function entries(PerimeterData $perimeter, array $proposalIds): Collection
    {
        if ($perimeter->credentialId !== null) {
            $entries = Proposal::query()->reviewableIn($perimeter, $proposalIds);
        } else {
            $reviewable = $this->perimeters->restrict(Proposal::query(), $perimeter, BrainResourceRegistryService::REVIEW, recordIds: $proposalIds)->pluck('id');
            $entries = $this->proposals->forDecision($perimeter, array_values($reviewable->all()));
        }

        return $entries->where('status', ProposalStatusEnum::Accepted)->get()->toBase()->keyBy('id');
    }
}
