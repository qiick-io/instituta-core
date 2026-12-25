<?php

declare(strict_types=1);

use App\Models\AgentLesson;
use App\Services\AgentLessonService;
use Illuminate\Database\Migrations\Migration;

/** Lesson approvals now depend on the rules a lesson cites and those of its area. Keep the valid ones. */
return new class extends Migration
{
    public function up(): void
    {
        AgentLesson::query()->useWritePdo()->whereNotNull('approval_fingerprint')
            ->eachById(static fn (AgentLesson $lesson) => app(AgentLessonService::class)->rebindApproval($lesson));
    }
};
