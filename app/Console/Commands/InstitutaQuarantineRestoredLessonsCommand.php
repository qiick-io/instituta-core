<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\ProposalStatusEnum;
use App\Models\AgentLesson;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Setting;
use App\Services\AgentLessonService;
use App\Services\AgentLessonSettingsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;

/** A restored backup cannot attest that a lesson survived subsequent withdrawal or erasure. */
final class InstitutaQuarantineRestoredLessonsCommand extends Command
{
    protected $signature = 'instituta:quarantine-restored-lessons {--force : Apply while the restored instance is isolated}';

    protected $description = 'Remove lesson payloads and disable lesson capture and recall after restoring a backup';

    public function handle(SettingsContract $settings): int
    {
        if (! $this->option('force')) {
            $this->error('Isolate the restored instance from traffic and workers, then run with --force.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($settings): void {
            Setting::query()->where('group', AgentLessonService::GROUP)->whereIn('key', AgentLessonSettingsService::switches())->delete();
            // Without a stored value the switches are on, so every organisation gets an explicit off.
            foreach (Organisation::query()->pluck('id') as $organisationId) {
                $settings->set(array_fill_keys(AgentLessonSettingsService::switches(), false), ScopeRef::organisation($organisationId));
            }
            $proposals = Proposal::query()->where(fn ($query) => $query
                ->whereIn('id', AgentLesson::query()->select('proposal_id'))
                ->orWhereIn('id', DB::table('agent_lesson_submissions')->select('proposal_id')));
            (clone $proposals)->update(['decision_note' => null]);
            $proposals->where('status', ProposalStatusEnum::Open->value)->update(['status' => ProposalStatusEnum::Rejected->value, 'body' => null]);
            DB::table('agent_lesson_submissions')->delete();
            AgentLesson::query()->delete();
        });

        $this->info('Restored lesson payloads and deliveries removed. Lesson capture, recall and automatic drafts are off for every organisation.');

        return self::SUCCESS;
    }
}
