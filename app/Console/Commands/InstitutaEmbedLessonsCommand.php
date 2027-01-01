<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\EmbedAgentLessonAction;
use App\Models\AgentLesson;
use App\Models\ItemSection;
use App\Services\BrainEmbeddingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Backfill at most one provider request per selected revision on each invocation. */
final class InstitutaEmbedLessonsCommand extends Command
{
    private const int MAX_LIMIT = 100;

    protected $signature = 'instituta:embed-lessons
        {--limit=25 : Maximum lesson revisions to inspect in this run (1–100)}
        {--after= : Resume after the last lesson UUID printed by the previous run}';

    protected $description = 'Backfill reviewed lesson vectors for the active embedding model';

    public function handle(EmbedAgentLessonAction $embed, BrainEmbeddingService $embeddings): int
    {
        if (! EmbedAgentLessonAction::isEnabled()) {
            $this->warn('Enable AI_EMBEDDINGS_ENABLED and AI_LESSON_RECALL_ENABLED to backfill lessons.');

            return self::SUCCESS;
        }

        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_LIMIT]]);
        $after = $this->option('after');
        if ($limit === false || ($after !== null && ! Str::isUuid($after))) {
            $this->error('Use --limit between 1 and 100 and a lesson UUID for --after.');

            return self::INVALID;
        }

        $model = $embeddings->activeModel();
        $embedded = ItemSection::query()->whereNotNull('lesson_revision_id')->whereHas('embeddings', fn ($query) => $query->where('embedding_model_id', $model->id))
            ->select('lesson_revision_id');
        $candidates = AgentLesson::query()->useWritePdo()->whereNotNull('approval_fingerprint')->whereNotNull('native_revision_id')
            ->whereNull('suspended_at')->where('expires_at', '>', now('UTC'))->whereNotIn('native_revision_id', $embedded)
            ->when($after !== null, fn ($query) => $query->where('id', '>', $after))->orderBy('id')->limit($limit)->get(['id', 'native_revision_id']);

        $totals = ['limit' => $limit, 'scanned' => $candidates->count(), 'requests' => 0, 'input_tokens' => 0, 'stored' => 0, 'failures' => 0];
        foreach ($candidates as $candidate) {
            if ($candidate->native_revision_id === null) {
                continue;
            }

            foreach ($embed->execute($candidate->id, $candidate->native_revision_id, $model) as $metric => $count) {
                $totals[$metric] += $count;
            }
        }

        Log::info('brain.lesson_embedding_backfill', [...$totals, 'model' => $model->name, 'version' => $model->version]);
        $this->info("Scanned {$totals['scanned']}, stored {$totals['stored']}, attempted {$totals['requests']} provider requests, received {$totals['input_tokens']} reported input tokens, failures {$totals['failures']}.");
        if ($candidates->count() === $limit) {
            $this->line('Continue with --after='.$candidates->last()?->id);
        }

        return $totals['failures'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
