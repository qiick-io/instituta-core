<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\BrainCallUsageData;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Models\AgentLesson;
use App\Services\BrainUsageTotalsService;
use Illuminate\Support\Facades\DB;
use PDOException;

/** Claims one delivery per lesson and session, including concurrent follow-ups. */
final class RecordAgentLessonDeliveryAction
{
    public function __construct(private readonly BrainUsageTotalsService $totals = new BrainUsageTotalsService) {}

    public function execute(AgentLesson $lesson, string $session): bool
    {
        try {
            return DB::transaction(function () use ($lesson, $session): bool {
                $this->totals->shareOrganisation($lesson->organisation_id);
                $deliveredAt = now('UTC');
                $isClaimed = DB::table('agent_lesson_deliveries')->insertOrIgnore([
                    'lesson_id' => $lesson->id,
                    'agent_session_id' => $session,
                    'product_id' => $lesson->product_id,
                    'activity_type' => $lesson->activity_type,
                    'delivered_at' => $deliveredAt,
                ]) === 1;

                // The claim expires with its session, so count it now.
                if ($isClaimed && $lesson->item_id !== null) {
                    $this->totals->addItems([[
                        'item_id' => $lesson->item_id, 'day' => $deliveredAt->toDateString(), 'section_key' => BrainCallUsageData::WHOLE_ITEM,
                        'organisation_id' => $lesson->organisation_id, ...BrainUsageTotalsService::NO_ITEM_HITS, 'lesson_deliveries' => 1,
                    ]]);
                }

                return $isClaimed;
            }, attempts: 3);
        } catch (PDOException|McpDatabaseTimeoutException $exception) {
            report($exception);

            return false;
        }
    }
}
