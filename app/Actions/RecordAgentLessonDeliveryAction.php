<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Data\BrainCallUsageData;
use App\Enums\AgentLessonDeliveryStateEnum;
use App\Models\AgentLesson;
use App\Services\AgentLessonService;
use App\Services\BrainUsageTotalsService;
use App\Services\Mcp\McpReadResponseService;
use Illuminate\Support\Facades\DB;
use PDOException;

/** Claims one delivery per lesson and session, including concurrent follow-ups. */
final class RecordAgentLessonDeliveryAction
{
    public function __construct(private readonly BrainUsageTotalsService $totals = new BrainUsageTotalsService) {}

    /** A query-start refusal escapes to recall so it can mark the response unavailable. */
    public function execute(AgentLesson $lesson, string $session, ?PerimeterData $reader = null): bool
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
                ]) === 1;

                // A repeat reported earlier in this task happened before the lesson arrived.
                if ($isClaimed) {
                    DB::table('agent_lesson_outcomes')->where('lesson_id', $lesson->id)->where('agent_session_id', $session)
                        ->where('delivery', AgentLessonDeliveryStateEnum::NotDelivered->value)->update(['delivery' => AgentLessonDeliveryStateEnum::After->value]);
                }

                // The claim expires with its session, so count it now.
                if ($isClaimed && $lesson->item_id !== null) {
                    $this->totals->addItems([[
                        'item_id' => $lesson->item_id, 'day' => $deliveredAt->toDateString(), 'section_key' => BrainCallUsageData::WHOLE_ITEM,
                        'organisation_id' => $lesson->organisation_id, ...BrainUsageTotalsService::NO_ITEM_HITS, 'lesson_deliveries' => 1,
                    ]]);
                }

                return $isClaimed;
            }, attempts: 3);
        } catch (PDOException $exception) {
            report($exception);

            return false;
        }
    }
}
