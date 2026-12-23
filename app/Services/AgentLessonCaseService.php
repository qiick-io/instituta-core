<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Enums\AgentLessonDeliveryStateEnum;
use App\Enums\AgentLessonOutcomeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Exceptions\ContractException;
use App\Models\AgentLesson;
use App\Models\Item;
use App\Models\Principal;
use App\Models\Proposal;
use App\Services\Authorization\BrainPerimeterQueryService;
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

    public function __construct(private AgentLessonService $lessons, private BrainPerimeterQueryService $perimeters) {}

    /** The published, open lesson a caller may name. Anything else is one and the same null. */
    public function published(PerimeterData $perimeter, string $productId, string $lessonId): ?AgentLesson
    {
        $lesson = AgentLesson::query()->useWritePdo()->where('product_id', $productId)
            ->whereNotNull('native_revision_id')->whereNotNull('approved_at')->find($lessonId);
        $isPublished = $lesson !== null && Proposal::query()->useWritePdo()->whereKey($lesson->proposal_id)
            ->where('status', ProposalStatusEnum::Accepted)->where('materialisation_status', ProposalMaterialisationStatusEnum::Applied)->exists();

        return $isPublished && ! $this->lessons->isEnded($lesson)
            && $this->perimeters->restrict(Item::query(), $perimeter, recordIds: [(string) $lesson->item_id])->whereKey($lesson->item_id)->exists()
            && $this->lessons->isReadable($perimeter, $lesson) && $this->lessons->hasReadableEvidence($lesson, $perimeter)
            ? $lesson : null;
    }

    /** The operator's key within one lesson. An earlier signing key keeps its value after a rotation. */
    public function operatorKey(string $lessonId, ?int $userId): ?string
    {
        if ($userId === null) {
            return null;
        }
        $keys = $this->operatorKeys($lessonId, $userId);

        return $this->rows($lessonId)->pluck('operator_key')->first(static fn (?string $known): bool => in_array($known, $keys, true)) ?? $keys[0];
    }

    /** Adds one outcome. False when this task record already counts for the lesson. */
    public function record(string $lessonId, string $taskItemId, AgentLessonOutcomeEnum $outcome, AgentLessonDeliveryStateEnum $delivery, ?int $userId, ?string $day = null): bool
    {
        if ($outcome === AgentLessonOutcomeEnum::Repeated
            && DB::table('agent_lesson_occurrences')->where('lesson_id', $lessonId)->where('task_item_id', $taskItemId)->exists()) {
            return false;
        }

        return DB::table('agent_lesson_outcomes')->insertOrIgnore([
            'lesson_id' => $lessonId, 'task_item_id' => $taskItemId, 'outcome' => $outcome->value, 'delivery' => $delivery->value,
            'operator_key' => $this->operatorKey($lessonId, $userId), 'recorded_on' => $day ?? now('UTC')->toDateString(),
        ]) === 1;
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

        $userIds = Principal::query()->useWritePdo()->where('organisation_id', $draft->organisation_id)
            ->where('type', Principal::HUMAN_TYPE)->whereNotNull('user_id')->pluck('user_id');
        foreach (DB::table('agent_lesson_occurrences')->where('lesson_id', $draft->id)->get() as $case) {
            // A lesson delivered in the task that drafted it again leaves the order of events open.
            $isKnownMiss = $case->agent_session_id !== null && ! $this->wasDelivered($lesson->id, $case->agent_session_id);
            $this->record(
                $lesson->id, $case->task_item_id, AgentLessonOutcomeEnum::Repeated,
                $isKnownMiss ? AgentLessonDeliveryStateEnum::NotDelivered : AgentLessonDeliveryStateEnum::Unknown,
                // The key belongs to the draft, so find its operator again to count them under the lesson.
                $case->operator_key === null ? null : $userIds->first(fn (int $userId): bool => in_array($case->operator_key, $this->operatorKeys($draft->id, $userId), true)),
                $case->recorded_on,
            );
        }
    }

    public function wasDelivered(string $lessonId, string $session): bool
    {
        return DB::table('agent_lesson_deliveries')->useWritePdo()->where('lesson_id', $lessonId)->where('agent_session_id', $session)->exists();
    }

    /** @return Collection<int, \stdClass> One row per task record, newest first. */
    public function rows(string $lessonId): Collection
    {
        return DB::table('agent_lesson_occurrences')->useWritePdo()->where('lesson_id', $lessonId)
            ->get(['task_item_id', 'operator_key', 'recorded_on'])
            ->concat(DB::table('agent_lesson_outcomes')->useWritePdo()->where('lesson_id', $lessonId)
                ->where('outcome', AgentLessonOutcomeEnum::Repeated->value)->get(['task_item_id', 'operator_key', 'recorded_on']))
            ->unique('task_item_id')->sortByDesc('recorded_on')->values();
    }

    /** Unlink an erased person from the cases their keys reported. The cases themselves name no one. */
    public function forgetOperator(int $userId): void
    {
        foreach (['agent_lesson_occurrences', 'agent_lesson_outcomes'] as $table) {
            foreach (DB::table($table)->whereNotNull('operator_key')->distinct()->pluck('lesson_id') as $lessonId) {
                DB::table($table)->where('lesson_id', $lessonId)->whereIn('operator_key', $this->operatorKeys($lessonId, $userId))
                    ->update(['operator_key' => null]);
            }
        }
    }

    /** @return non-empty-list<string> */
    private function operatorKeys(string $lessonId, int $userId): array
    {
        return array_map(static fn (string $key): string => hash_hmac('sha256', 'lesson_operator|'.$lessonId.'|'.$userId, $key), $this->lessons->signingKeys());
    }
}
