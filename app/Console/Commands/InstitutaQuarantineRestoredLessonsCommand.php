<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\AgentLessonSignalEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\AgentLesson;
use App\Models\Proposal;
use App\Models\Setting;
use App\Services\AgentLessonService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** A restored backup cannot attest that a lesson survived subsequent withdrawal or erasure. */
final class InstitutaQuarantineRestoredLessonsCommand extends Command
{
    protected $signature = 'instituta:quarantine-restored-lessons {--force : Apply while the restored instance is isolated}';

    protected $description = 'Remove lesson payloads and disable lesson capture and recall after restoring a backup';

    public function handle(): int
    {
        if (! $this->option('force')) {
            $this->error('Isolate the restored instance from traffic and workers, then run with --force.');

            return self::FAILURE;
        }

        DB::transaction(function (): void {
            Setting::query()->where('group', AgentLessonService::GROUP)->whereIn('key', [
                AgentLessonService::CAPTURE_ENABLED, AgentLessonService::RECALL_ENABLED,
                ...array_map(static fn (AgentLessonSignalEnum $signal): string => $signal->settingKey(), AgentLessonSignalEnum::cases()),
            ])->delete();
            $proposals = Proposal::query()->where(fn ($query) => $query
                ->whereIn('id', AgentLesson::query()->select('proposal_id'))
                ->orWhereIn('id', DB::table('agent_lesson_submissions')->select('proposal_id')));
            (clone $proposals)->update(['decision_note' => null]);
            $proposals->where('status', ProposalStatusEnum::Open->value)->update(['status' => ProposalStatusEnum::Rejected->value, 'body' => null]);
            DB::table('agent_lesson_submissions')->delete();
            AgentLesson::query()->delete();
        });

        $this->info('Restored lesson payloads and deliveries removed. Lesson capture and recall are off.');

        return self::SUCCESS;
    }
}
