<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Enums\AgentLessonDeliveryStateEnum;
use App\Enums\AgentLessonOutcomeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\Item;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterQueryService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The cases of one lesson: each task record counts once, before and after approval. Operators are
 * told apart only within a lesson, by a keyed hash, so nothing here can count a person's mistakes.
 */
final readonly class AgentLessonCaseService
{
    // Bounds what reports can add to one lesson. A busier lesson has long proved its point.
    public const int MAX_OUTCOMES = 1000;

    private const int EVIDENCE_BATCH_SIZE = 150;

    public function __construct(private AgentLessonService $lessons, private BrainPerimeterQueryService $perimeters) {}

    /** The published, open lesson a caller may name. Anything else is one and the same null. */
    public function published(PerimeterData $perimeter, string $productId, string $lessonId): ?AgentLesson
    {
        $lesson = AgentLesson::query()->useWritePdo()->where('product_id', $productId)
            ->whereNotNull('native_revision_id')->whereNotNull('approved_at')->find($lessonId);
        $isPublished = $lesson !== null && Proposal::query()->useWritePdo()->whereKey($lesson->proposal_id)
            ->where('status', ProposalStatusEnum::Accepted)->where('materialisation_status', ProposalMaterialisationStatusEnum::Applied)->exists();

        return $isPublished && ! $this->lessons->isEnded($lesson, $perimeter)
            && $this->perimeters->restrict(Item::query(), $perimeter, recordIds: [(string) $lesson->item_id])->whereKey($lesson->item_id)->exists()
            && $this->lessons->isReadable($perimeter, $lesson) && $this->lessons->hasReadableEvidence($lesson, $perimeter)
            ? $lesson : null;
    }

    /**
     * Prove the metrics' candidate items by key. Lesson shells also require live origin and evidence checks.
     *
     * @param  list<string>  $itemIds
     * @return list<string>
     */
    public function visibleItemIds(PerimeterData $perimeter, array $itemIds): array
    {
        $visible = [];
        foreach (array_chunk($itemIds, self::EVIDENCE_BATCH_SIZE) as $batch) {
            $items = $this->perimeters->restrict(Item::query(), $perimeter, shouldUseRecordLookup: true, recordIds: $batch);
            array_push($visible, ...$items->whereKey($batch)->pluck('items.id')->all());
        }

        return array_values(array_diff($visible, $this->hiddenItemIds($perimeter, $visible)));
    }

    /**
     * Lesson shells whose text or evidence the reader may not see now. The shell itself is an
     * ordinary item, so a citation of it needs this extra check.
     *
     * @param  list<string>  $itemIds
     * @return list<string>
     */
    public function hiddenItemIds(PerimeterData $perimeter, array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        // Start from the shells: a withdrawn or quarantined lesson has no row left to check.
        $shells = Item::query()->useWritePdo()->whereIn('id', $itemIds)->where('path', 'like', AgentLessonService::PATH_PREFIX.'%')
            ->whereIn('source_id', Source::query()->where('provider', SourceProviderEnum::Native->value)->select('id'))->pluck('id');
        if ($shells->isEmpty()) {
            return [];
        }

        $visible = [];
        foreach (AgentLesson::query()->useWritePdo()->whereIn('item_id', $shells)->get()->groupBy('organisation_id') as $organisationLessons) {
            foreach ($organisationLessons->chunk(self::EVIDENCE_BATCH_SIZE) as $batch) {
                $readable = $this->lessons->readable($perimeter, $batch->values());
                array_push($visible, ...$this->lessons->withReadableEvidence($perimeter, $readable)->pluck('item_id')->all());
            }
        }

        return array_values($shells->diff($visible)->all());
    }

    /** A keyed hash of the operator that differs per lesson. */
    public function operatorKey(string $lessonId, ?int $userId): ?string
    {
        return $userId === null ? null : $this->operatorKeys($lessonId, $userId)[0];
    }

    /**
     * How many known people reported these cases. A key that matches nobody, such as one signed
     * with a retired application key, counts as none and never as another person.
     *
     * @param  Collection<int, \stdClass>  $cases
     * @param  Collection<int, int>|null  $operators  Those of the organisation, already read for a list of lessons.
     */
    public function operatorCount(AgentLesson $lesson, Collection $cases, ?Collection $operators = null): int
    {
        $known = $cases->pluck('operator_key')->filter()->unique();

        return ($operators ?? $this->operators($lesson->organisation_id))
            ->filter(fn (int $userId): bool => $known->intersect($this->operatorKeys($lesson->id, $userId))->isNotEmpty())->count();
    }

    /**
     * The day the session's task entered the daily totals of the lesson's activity. Null when it did
     * not, or when the session already has a case of this lesson, so a rate never exceeds its tasks.
     */
    public function countedOn(string $lessonId, ?string $session): ?string
    {
        $lesson = $session === null ? null : AgentLesson::query()->useWritePdo()->find($lessonId, ['id', 'product_id', 'activity_type']);
        if ($lesson === null) {
            return null;
        }
        foreach (['agent_lesson_occurrences', 'agent_lesson_outcomes', 'agent_lesson_session_outcomes'] as $table) {
            if (DB::table($table)->useWritePdo()->where('lesson_id', $lessonId)->where('agent_session_id', $session)->whereNotNull('counted_on')->sharedLock()->exists()) {
                return null;
            }
        }
        $startedAt = DB::table('contract_calls')->useWritePdo()->where('agent_session_id', $session)->where('is_task_start', true)
            ->where('target_product_id', $lesson->product_id)->where('activity_type', $lesson->activity_type)->min('called_at');

        return is_string($startedAt) ? CarbonImmutable::parse($startedAt, 'UTC')->toDateString() : null;
    }

    /** Adds one outcome. False when this task record already counts for the lesson. */
    public function record(string $lessonId, string $taskItemId, AgentLessonOutcomeEnum $outcome, AgentLessonDeliveryStateEnum $delivery, ?int $userId, ?string $session, ?string $day = null, ?string $reason = null): bool
    {
        if ($session !== null) {
            $this->bindSession($lessonId, $session, $taskItemId);
        }
        if ($outcome !== AgentLessonOutcomeEnum::NewMistake
            && DB::table('agent_lesson_occurrences')->where('lesson_id', $lessonId)->where('task_item_id', $taskItemId)
                ->where('is_follow_up', false)->sharedLock()->exists()) {
            return false;
        }
        // One task cannot both repeat the mistake and avoid it. The mistake wins, whichever report comes first.
        $sameTask = DB::table('agent_lesson_outcomes')->where('lesson_id', $lessonId)->where('task_item_id', $taskItemId);
        if ($outcome === AgentLessonOutcomeEnum::Repeated) {
            $sameTask->where('outcome', AgentLessonOutcomeEnum::Helped->value)->delete();
        } elseif ($outcome === AgentLessonOutcomeEnum::Helped && $sameTask->where('outcome', AgentLessonOutcomeEnum::Repeated->value)->sharedLock()->exists()) {
            return false;
        }

        // A later report from the same session settles a delivery the first one could not tell. Only that session saw the order.
        if ($outcome === AgentLessonOutcomeEnum::Repeated && $delivery !== AgentLessonDeliveryStateEnum::Unknown && $session !== null
            && DB::table('agent_lesson_outcomes')->where('lesson_id', $lessonId)->where('task_item_id', $taskItemId)->where('agent_session_id', $session)
                ->where('outcome', $outcome->value)->where('delivery', AgentLessonDeliveryStateEnum::Unknown->value)
                ->update(['delivery' => $delivery->value]) > 0) {
            return false;
        }

        return DB::table('agent_lesson_outcomes')->insertOrIgnore([
            'lesson_id' => $lessonId, 'task_item_id' => $taskItemId, 'outcome' => $outcome->value, 'delivery' => $delivery->value,
            'operator_key' => $this->operatorKey($lessonId, $userId), 'recorded_on' => $day ?? now('UTC')->toDateString(),
            'counted_on' => $outcome === AgentLessonOutcomeEnum::Repeated ? $this->countedOn($lessonId, $session) : null, 'agent_session_id' => $session,
            'reason' => $reason,
        ]) === 1;
    }

    /**
     * Adds one outcome that stands on its context session, without a task record. False when this session
     * already counts for the lesson: with the same outcome, with a record, or with a case of its own.
     */
    public function recordOnSession(string $lessonId, string $session, AgentLessonOutcomeEnum $outcome, AgentLessonDeliveryStateEnum $delivery, ?int $userId, ?string $reason = null): bool
    {
        $keys = $this->sessionKeys($lessonId, $session);
        $isCounted = DB::table('agent_lesson_session_records')->where('lesson_id', $lessonId)->whereIn('session_key', $keys)->sharedLock()->exists()
            || DB::table('agent_lesson_outcomes')->where('lesson_id', $lessonId)->where('agent_session_id', $session)->sharedLock()->exists()
            || ($outcome !== AgentLessonOutcomeEnum::NewMistake
                && DB::table('agent_lesson_occurrences')->where('lesson_id', $lessonId)->where('agent_session_id', $session)
                    ->where('is_follow_up', false)->sharedLock()->exists());
        if ($isCounted) {
            return false;
        }
        // One task cannot both repeat the mistake and avoid it. The mistake wins, whichever report comes first.
        $sameTask = static fn () => DB::table('agent_lesson_session_outcomes')->where('lesson_id', $lessonId)->whereIn('session_key', $keys);
        if ($outcome === AgentLessonOutcomeEnum::Repeated) {
            $sameTask()->where('outcome', AgentLessonOutcomeEnum::Helped->value)->delete();
        } elseif ($outcome === AgentLessonOutcomeEnum::Helped && $sameTask()->where('outcome', AgentLessonOutcomeEnum::Repeated->value)->sharedLock()->exists()) {
            return false;
        }
        if ($sameTask()->where('outcome', $outcome->value)->sharedLock()->exists()) {
            return false;
        }

        return DB::table('agent_lesson_session_outcomes')->insertOrIgnore([
            'lesson_id' => $lessonId, 'session_key' => $keys[0], 'outcome' => $outcome->value, 'delivery' => $delivery->value,
            'operator_key' => $this->operatorKey($lessonId, $userId), 'recorded_on' => now('UTC')->toDateString(),
            'counted_on' => $outcome === AgentLessonOutcomeEnum::Repeated ? $this->countedOn($lessonId, $session) : null, 'agent_session_id' => $session,
            'reason' => $reason,
        ]) === 1;
    }

    /**
     * Ties a session to the task record it reported, also when another session counted that record first,
     * and drops its session reports: the record now stands for the task.
     */
    private function bindSession(string $lessonId, string $session, string $taskItemId): void
    {
        $keys = $this->sessionKeys($lessonId, $session);
        DB::table('agent_lesson_session_records')->insertOrIgnore(['lesson_id' => $lessonId, 'session_key' => $keys[0], 'task_item_id' => $taskItemId]);
        DB::table('agent_lesson_session_outcomes')->where('lesson_id', $lessonId)->whereIn('session_key', $keys)->delete();
    }

    /**
     * A keyed hash of the session per lesson, current application key first. It outlives the session without
     * naming it, and cannot be joined across lessons.
     *
     * @return non-empty-list<string>
     */
    public function sessionKeys(string $lessonId, string $session): array
    {
        return array_map(static fn (string $key): string => hash_hmac('sha256', 'lesson_session|'.$lessonId.'|'.strtolower($session), $key), $this->lessons->signingKeys());
    }

    /** Count the tasks of a draft as repeats of a published lesson, before the draft is rejected. */
    public function countDraft(PerimeterData $perimeter, ?AgentLesson $draft, string $lessonId): void
    {
        $lesson = $draft === null ? null : $this->published($perimeter, $draft->product_id, $lessonId);
        if ($draft === null || $lesson === null || ! $this->lessons->isReadable($perimeter, $draft)
            || ! $this->lessons->isEnabled($draft->organisation_id, $draft->product_id, AgentLessonService::CAPTURE_ENABLED)
            || $draft->activity_type !== $lesson->activity_type || $draft->outcome_kind !== 'mistake' || $lesson->outcome_kind !== 'mistake') {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The draft is not a repeat of a published lesson about the same activity.');
        }

        $userIds = $this->operators($draft->organisation_id);
        // Sessions before cases, as the pruning of expired sessions locks them.
        DB::table('agent_sessions')->whereIn('id', DB::table('agent_lesson_occurrences')->where('lesson_id', $draft->id)->whereNotNull('agent_session_id')->pluck('agent_session_id'))
            ->orderBy('id')->sharedLock()->get(['id']);
        foreach (DB::table('agent_lesson_occurrences')->where('lesson_id', $draft->id)->lockForUpdate()->get() as $case) {
            // A lesson delivered in the task that drafted it again leaves the order of events open.
            $isKnownMiss = $case->agent_session_id !== null && ! $this->wasDelivered($lesson->id, $case->agent_session_id);
            $this->record(
                $lesson->id, $case->task_item_id, AgentLessonOutcomeEnum::Repeated,
                $isKnownMiss ? AgentLessonDeliveryStateEnum::NotDelivered : AgentLessonDeliveryStateEnum::Unknown,
                // The key belongs to the draft, so find its operator again to count them under the lesson.
                $case->operator_key === null ? null : $userIds->first(fn (int $userId): bool => in_array($case->operator_key, $this->operatorKeys($draft->id, $userId), true)),
                $case->agent_session_id, $case->recorded_on,
            );
        }
    }

    /** The product of a lesson that reached a session of this credential. Any other session answers null. */
    public function deliveredProductId(string $lessonId, string $session, ApiKey $key): ?string
    {
        return DB::table('agent_lesson_deliveries')->useWritePdo()->where('lesson_id', $lessonId)
            ->whereIn('agent_session_id', DB::table('agent_sessions')->where('id', $session)->where('api_key_id', $key->id)->select('id'))
            ->value('product_id');
    }

    public function wasDelivered(string $lessonId, string $session): bool
    {
        return DB::table('agent_lesson_deliveries')->useWritePdo()->where('lesson_id', $lessonId)->where('agent_session_id', $session)->sharedLock()->exists();
    }

    /**
     * What became of one published lesson, as counts only. No rate: that needs the task totals of the product report.
     *
     * @return array{approved_at: string|null, deliveries: int, helped: int, repeats: int, new_mistakes: int}
     */
    public function history(AgentLesson $lesson): array
    {
        $outcomes = DB::table('agent_lesson_outcomes')->where('lesson_id', $lesson->id)->groupBy('outcome')->selectRaw('outcome, count(*) as total')->pluck('total', 'outcome')
            ->mergeRecursive(DB::table('agent_lesson_session_outcomes')->where('lesson_id', $lesson->id)->groupBy('outcome')->selectRaw('outcome, count(*) as total')->pluck('total', 'outcome'))
            ->map(static fn (mixed $total): int => (int) array_sum((array) $total));

        return [
            'approved_at' => $lesson->approved_at?->toIso8601String(),
            // shortcut: brain_item_days is pruned after 25 months, keep a total on the lesson if one lives longer.
            'deliveries' => (int) DB::table('brain_item_days')->where('item_id', $lesson->item_id)->sum('lesson_deliveries'),
            'helped' => (int) ($outcomes[AgentLessonOutcomeEnum::Helped->value] ?? 0),
            'repeats' => (int) ($outcomes[AgentLessonOutcomeEnum::Repeated->value] ?? 0),
            'new_mistakes' => (int) ($outcomes[AgentLessonOutcomeEnum::NewMistake->value] ?? 0),
        ];
    }

    /**
     * @param  bool  $isLocking  Read the last commit inside a decision whose snapshot may be older.
     * @return Collection<int, \stdClass> One row per task record, newest first.
     */
    public function rows(string $lessonId, bool $isLocking = false): Collection
    {
        return $this->rowsOf([$lessonId], $isLocking)->get($lessonId) ?? new Collection;
    }

    /**
     * @param  list<string>  $lessonIds
     * @return Collection<string, Collection<int, \stdClass>> The rows of each lesson that has any, by lesson ID.
     */
    public function rowsOf(array $lessonIds, bool $isLocking = false): Collection
    {
        $columns = ['lesson_id', 'task_item_id', 'operator_key', 'recorded_on'];

        return DB::table('agent_lesson_occurrences')->useWritePdo()->whereIn('lesson_id', $lessonIds)
            ->when($isLocking, fn ($query) => $query->sharedLock())->get($columns)
            ->concat(DB::table('agent_lesson_outcomes')->useWritePdo()->whereIn('lesson_id', $lessonIds)
                ->where('outcome', AgentLessonOutcomeEnum::Repeated->value)
                ->when($isLocking, fn ($query) => $query->sharedLock())->get($columns))
            ->groupBy('lesson_id')->map(static fn (Collection $rows): Collection => $rows->unique('task_item_id')->sortByDesc('recorded_on')->values());
    }

    /** An occurrence takes precedence over a repeat outcome recorded against the same task. */
    public function thirdCaseOn(AgentLesson $lesson): ?string
    {
        $occurrences = DB::table('agent_lesson_occurrences')->where('lesson_id', $lesson->id);
        $reported = DB::table('agent_lesson_outcomes')->where('lesson_id', $lesson->id)
            ->where('outcome', AgentLessonOutcomeEnum::Repeated->value)
            ->whereNotIn('task_item_id', (clone $occurrences)->select('task_item_id'))->select('recorded_on');
        $cases = $occurrences->select('recorded_on')->unionAll($reported);

        return DB::query()->fromSub($cases, 'cases')->selectRaw('coalesce(recorded_on, ?) as case_on', [$lesson->approved_at?->toDateString()])
            ->orderBy('case_on')->offset(AgentLessonEndingService::MIN_CASES - 1)->limit(1)->value('case_on');
    }

    /**
     * Unlink an erased person from the cases their keys reported. A key nobody else matches is
     * cleared too: it could be theirs under an application key that was retired since.
     */
    public function forgetOperator(int $erasedUserId): void
    {
        foreach (AgentLesson::query()->select(['id', 'organisation_id'])->where(fn ($query) => $query
            ->whereIn('id', DB::table('agent_lesson_occurrences')->whereNotNull('operator_key')->select('lesson_id'))
            ->orWhereIn('id', DB::table('agent_lesson_outcomes')->whereNotNull('operator_key')->select('lesson_id'))
            ->orWhereIn('id', DB::table('agent_lesson_session_outcomes')->whereNotNull('operator_key')->select('lesson_id')))->lazyById() as $lesson) {
            $kept = $this->operators($lesson->organisation_id)->reject(fn (int $userId): bool => $userId === $erasedUserId)
                ->flatMap(fn (int $userId): array => $this->operatorKeys($lesson->id, $userId))->all();
            foreach (['agent_lesson_occurrences', 'agent_lesson_outcomes', 'agent_lesson_session_outcomes'] as $table) {
                DB::table($table)->where('lesson_id', $lesson->id)->whereNotNull('operator_key')->whereNotIn('operator_key', $kept)->update(['operator_key' => null]);
            }
        }
    }

    /** @return Collection<int, int> The user IDs of the people in the organisation. */
    public function operators(string $organisationId): Collection
    {
        return Principal::query()->useWritePdo()->where('organisation_id', $organisationId)->where('type', Principal::HUMAN_TYPE)
            ->whereNotNull('user_id')->toBase()->pluck('user_id')->map(static fn (mixed $userId): int => (int) $userId)->values();
    }

    /** @return non-empty-list<string> */
    private function operatorKeys(string $lessonId, int $userId): array
    {
        return array_map(static fn (string $key): string => hash_hmac('sha256', 'lesson_operator|'.$lessonId.'|'.$userId, $key), $this->lessons->signingKeys());
    }
}
