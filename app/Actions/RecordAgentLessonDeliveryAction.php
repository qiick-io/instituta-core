<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\McpDatabaseTimeoutException;
use App\Models\AgentLesson;
use Illuminate\Support\Facades\DB;
use PDOException;

/** Claims one delivery per lesson and session, including concurrent follow-ups. */
final class RecordAgentLessonDeliveryAction
{
    public function execute(AgentLesson $lesson, string $session): bool
    {
        try {
            return DB::transaction(fn (): bool => DB::table('agent_lesson_deliveries')->insertOrIgnore([
                'lesson_id' => $lesson->id,
                'agent_session_id' => $session,
                'product_id' => $lesson->product_id,
                'activity_type' => $lesson->activity_type,
                'delivered_at' => now(),
            ]) === 1, attempts: 3);
        } catch (PDOException|McpDatabaseTimeoutException $exception) {
            report($exception);

            return false;
        }
    }
}
