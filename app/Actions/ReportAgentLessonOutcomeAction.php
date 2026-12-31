<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\AgentLessonOutcomeData;
use App\Enums\AgentLessonDeliveryStateEnum;
use App\Enums\AgentLessonOutcomeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Services\AgentLessonCaseService;
use App\Services\AgentLessonDraftIntakeService;
use App\Services\AgentLessonService;
use App\Services\ContractAuditService;
use App\Services\CredentialLockService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\ProposalContentScreeningService;
use App\Services\VaultSnapshotService;
use Illuminate\Support\Facades\DB;

/**
 * Links a follow-up task to a published lesson: the mistake came back, the lesson caused a new one,
 * or it helped. It feeds counts and the review page, and never changes the lesson, its approval or ranking.
 */
final readonly class ReportAgentLessonOutcomeAction
{
    public function __construct(
        private AgentLessonService $lessons,
        private AgentLessonCaseService $cases,
        private AgentLessonDraftIntakeService $intake,
        private VaultSnapshotService $snapshots,
        private ContractAuditService $audit,
        private PerimeterScopeColumnsService $scopes,
        private ProposalContentScreeningService $screening,
    ) {}

    /**
     * False when this task record, or this session without a record, already counts for the lesson.
     *
     * @param  mixed  $productId  The product of the lesson, for a credential that covers more than one.
     */
    public function execute(PerimeterData $perimeter, ApiKey $key, AgentLessonOutcomeData $report, mixed $productId = null): bool
    {
        $organisationId = $key->organisation_id;
        // The session belongs to the scope of the credential, which can be broader than the product.
        $sessionPerimeter = $perimeter;
        if ($productId === null && $perimeter->scopeType !== ScopeTypeEnum::Product) {
            // A delivery to this session already names the product.
            $productId = $this->cases->deliveredProductId($report->lessonId, $report->session, $key);
        }
        $perimeter = $this->lessons->withinProduct($perimeter, $productId);
        if ($perimeter->credentialId !== $key->id || $organisationId === null
            || ! $this->scopes->coversProduct($key->scope_type, $key->scope_id, $perimeter->scopeId)
            || ! $this->lessons->isEnabled($organisationId, $perimeter->scopeId, AgentLessonService::CAPTURE_ENABLED)) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, $this->lessons->captureProblem($perimeter) ?? AgentLessonService::CAPTURE_OFF);
        }
        $this->snapshots->select($sessionPerimeter, $key, $report->session, null);

        return DB::transaction(function () use ($perimeter, $key, $report, $organisationId): bool {
            app(CredentialLockService::class)->share($perimeter->principalId, $key->id);
            // Draft intake and lesson decisions hold the same row, so counts and endings do not race.
            Organisation::query()->lockForUpdate()->findOrFail($organisationId);
            // The session before its deliveries, as the pruning of expired sessions locks them.
            DB::table('agent_sessions')->where('id', $report->session)->sharedLock()->first(['id'])
                ?? throw new ContractException(ContractErrorCodeEnum::NotFound, 'Snapshot not found in your perimeter.');
            $lesson = $this->cases->published($perimeter, $perimeter->scopeId, $report->lessonId);
            $activity = $key->metadata['lesson_activity_type'] ?? null;
            if ($lesson === null || ($activity !== null && $activity !== $lesson->activity_type)) {
                throw new ContractException(ContractErrorCodeEnum::NotFound, 'lesson_id is not a published lesson in your perimeter.');
            }

            $delivery = $this->delivery($report, $lesson->id);
            // Without a record the session is the task, so it must have received the lesson. The same answer as an unknown lesson.
            if ($report->taskReference === null && $delivery === AgentLessonDeliveryStateEnum::NotDelivered) {
                throw new ContractException(ContractErrorCodeEnum::NotFound, 'lesson_id is not a published lesson in your perimeter.');
            }
            $problem = match ($report->outcome) {
                AgentLessonOutcomeEnum::Repeated => $lesson->outcome_kind !== 'mistake' ? 'Only a lesson about a mistake can repeat.' : null,
                AgentLessonOutcomeEnum::NotHelped => $delivery === AgentLessonDeliveryStateEnum::NotDelivered ? 'A lesson can fail to help only after it was delivered in this session.' : null,
                default => $delivery !== AgentLessonDeliveryStateEnum::Before ? match ($report->outcome) {
                    AgentLessonOutcomeEnum::NewMistake => 'A lesson can cause a new mistake only after it was delivered in this session.',
                    AgentLessonOutcomeEnum::Applied => 'A lesson can be applied only after it was delivered in this session.',
                    default => 'A lesson can help only after it was delivered in this session.',
                } : null,
            };
            if ($problem !== null) {
                throw new ContractException(ContractErrorCodeEnum::InvalidChange, $problem);
            }
            if ($report->reason !== null) {
                $this->screening->assertSafe([$report->reason]);
                $this->screening->assertNoInlineCredentials([$report->reason]);
            }
            $taskItemId = $report->taskReference === null ? null : $this->intake->taskItemId($perimeter, $report->taskReference);
            $reports = DB::table('agent_lesson_outcomes')->where('lesson_id', $lesson->id)->count() + DB::table('agent_lesson_session_outcomes')->where('lesson_id', $lesson->id)->count();
            if ($reports >= AgentLessonCaseService::MAX_OUTCOMES) {
                throw new ContractException(ContractErrorCodeEnum::QuotaExceeded, 'This lesson has enough reports. Continue the task without another one.');
            }

            $isNew = $taskItemId === null
                ? $this->cases->recordOnSession($lesson->id, $report->session, $report->outcome, $delivery, $key->created_by, $report->reason)
                : $this->cases->record($lesson->id, $taskItemId, $report->outcome, $delivery, $key->created_by, $report->session, null, $report->reason);
            $this->audit->record('instituta_feedback', $perimeter, $key, [(string) $lesson->item_id]);

            return $isNew;
        }, attempts: 3);
    }

    /** The server knows whether the lesson reached the session. Only the agent knows what came first. */
    private function delivery(AgentLessonOutcomeData $report, string $lessonId): AgentLessonDeliveryStateEnum
    {
        if (! $this->cases->wasDelivered($lessonId, $report->session)) {
            return AgentLessonDeliveryStateEnum::NotDelivered;
        }

        return match ($report->wasDeliveredFirst) {
            true => AgentLessonDeliveryStateEnum::Before,
            false => AgentLessonDeliveryStateEnum::After,
            null => throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'This session received the lesson. Send was_delivered_first: true if it arrived before the mistake or the step it helped with, false if after.'),
        };
    }
}
