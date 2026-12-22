<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\AgentLesson;
use Illuminate\Support\Facades\DB;

/** Claims one delivery per lesson and session, including concurrent follow-ups. */
final class RecordAgentLessonDeliveryAction
{
    public function execute(AgentLesson $lesson, string $session): bool
    {
        return DB::table('agent_lesson_deliveries')->insertOrIgnore([
            'lesson_id' => $lesson->id,
            'agent_session_id' => $session,
            'product_id' => $lesson->product_id,
            'activity_type' => $lesson->activity_type,
            'delivered_at' => now(),
        ]) === 1;
    }
}
