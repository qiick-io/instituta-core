<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Data\BrainCallUsageData;
use App\Enums\AgentLessonDeliveryStateEnum;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Models\AgentLesson;
use App\Services\AgentLessonService;
use App\Services\BrainUsageTotalsService;
use App\Services\Mcp\McpReadResponseService;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Support\Facades\DB;
use PDOException;

/** Claims one delivery per lesson and session, including concurrent follow-ups. */
final class RecordAgentLessonDeliveryAction
{
    /** Bounds the locks of one counting transaction. */
    public const int COUNT_BATCH_SIZE = 500;

    public function __construct(private readonly BrainUsageTotalsService $totals = new BrainUsageTotalsService) {}

    /**
     * A query-start refusal escapes to recall so it can mark the response unavailable.
     *
     * @return bool|null Whether this request claimed the delivery, or null when another request of the
     *                   session holds the claim or a statement ran out of time, so recall should stop.
     */
    public function execute(AgentLesson $lesson, string $session, ?PerimeterData $reader = null): ?bool
    {
        try {
            McpReadResponseService::active()?->beginLessonDelivery();

            return DB::transaction(function () use ($lesson, $session, $reader): bool {
                $this->totals->shareOrganisation($lesson->organisation_id);
                // An ending holds this lock exclusively. Check it here, or a waiting request delivers a closed lesson.
                if (app(AgentLessonService::class)->isEnded($lesson, $reader)) {
                    return false;
                }
                $deliveredAt = now('UTC');
                $isClaimed = DB::table('agent_lesson_deliveries')->insertOrIgnore([
                    'lesson_id' => $lesson->id,
                    'agent_session_id' => $session,
                    'product_id' => $lesson->product_id,
                    'activity_type' => $lesson->activity_type,
                    'delivered_at' => $deliveredAt,
                    'is_count_pending' => $lesson->item_id !== null,
                ]) === 1;

                // A repeat reported earlier in this task happened before the lesson arrived.
                if ($isClaimed) {
                    DB::table('agent_lesson_outcomes')->where('lesson_id', $lesson->id)->where('agent_session_id', $session)
                        ->where('delivery', AgentLessonDeliveryStateEnum::NotDelivered->value)->update(['delivery' => AgentLessonDeliveryStateEnum::After->value]);
                }

                // The daily total is one row per lesson, so counting inside the request-long lesson transaction would hold
                // it against every other session. Count it once the claim commits. If that fails, the usage rollup counts it.
                if ($isClaimed && $lesson->item_id !== null) {
                    DB::afterCommit(fn () => rescue(fn () => $this->countPending($lesson->organisation_id, $lesson->id, $session)));
                }

                return $isClaimed;
            }, attempts: 3);
        } catch (PDOException $exception) {
            report($exception);

            // A parallel request of the same session holds this claim until its answer is sent. Waiting for the next one would too.
            return McpDatabaseTimeoutException::isDatabaseTimeout($exception) || app(ConcurrencyErrorDetector::class)->causedByConcurrencyError($exception)
                ? null : false;
        }
    }

    /**
     * Adds the daily totals of the organisation's deliveries that are still pending, each exactly once:
     * a delivery leaves the pending state in the same transaction that counts it.
     *
     * @return int The deliveries counted.
     */
    /** @param  string|list<int|string>|null  $sessions */
    public function countPending(string $organisationId, ?string $lessonId = null, string|array|null $sessions = null): int
    {
        return DB::transaction(function () use ($organisationId, $lessonId, $sessions): int {
            $this->totals->shareOrganisation($organisationId);
            $pending = DB::table('agent_lesson_deliveries')
                ->join('agent_lessons', 'agent_lessons.id', '=', 'agent_lesson_deliveries.lesson_id')
                ->where('agent_lessons.organisation_id', $organisationId)->where('agent_lesson_deliveries.is_count_pending', true)
                ->when($lessonId !== null, fn ($query) => $query->where('agent_lesson_deliveries.lesson_id', $lessonId))
                ->when($sessions !== null, fn ($query) => $query->whereIn('agent_lesson_deliveries.agent_session_id', (array) $sessions))
                ->orderBy('agent_lesson_deliveries.lesson_id')->orderBy('agent_lesson_deliveries.agent_session_id')->limit(self::COUNT_BATCH_SIZE)
                ->get(['agent_lesson_deliveries.lesson_id', 'agent_lesson_deliveries.agent_session_id', 'agent_lesson_deliveries.delivered_at', 'agent_lessons.item_id']);
            $firstKeptDay = BrainUsageTotalsService::firstKeptDay();
            $rows = [];
            foreach ($pending as $delivery) {
                // A concurrent counter may have taken this delivery first.
                $isTaken = DB::table('agent_lesson_deliveries')->where('lesson_id', $delivery->lesson_id)
                    ->where('agent_session_id', $delivery->agent_session_id)->where('is_count_pending', true)->update(['is_count_pending' => false]) === 1;
                $day = substr((string) $delivery->delivered_at, 0, 10);
                if ($isTaken && $delivery->item_id !== null && $day >= $firstKeptDay) {
                    // One upsert row per total: PostgreSQL and SQLite refuse to update one row twice in a statement.
                    $rows[$delivery->item_id.'|'.$day] ??= [
                        'item_id' => $delivery->item_id, 'day' => $day, 'section_key' => BrainCallUsageData::WHOLE_ITEM,
                        'organisation_id' => $organisationId, ...BrainUsageTotalsService::NO_ITEM_HITS, 'lesson_deliveries' => 0,
                    ];
                    $rows[$delivery->item_id.'|'.$day]['lesson_deliveries']++;
                }
            }
            if ($rows !== []) {
                $this->totals->addItems(array_values($rows));
            }

            return count($pending);
        }, attempts: 3);
    }
}
