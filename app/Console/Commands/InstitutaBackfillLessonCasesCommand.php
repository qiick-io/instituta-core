<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\BackfillLessonCasesAction;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Folds verifiable legacy drafts into the canonical review queue without deleting history. */
final class InstitutaBackfillLessonCasesCommand extends Command
{
    protected $signature = 'instituta:backfill-lesson-cases {--after= : Resume after this proposal UUID} {--batch=100 : Maximum proposals to check}';

    protected $description = 'Link legacy duplicate lesson drafts to their oldest readable canonical draft';

    public function handle(BackfillLessonCasesAction $backfill): int
    {
        $after = $this->option('after');
        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => BackfillLessonCasesAction::MAX_BATCH]]);
        if (($after !== null && ! Str::isUuid($after)) || $batch === false) {
            $this->error('Provide a proposal UUID and a batch size from 1 to '.BackfillLessonCasesAction::MAX_BATCH.'.');

            return self::FAILURE;
        }

        $result = $backfill->execute($after, $batch);
        $this->info('Merged '.$result['merged'].' drafts. '.($result['after'] === null ? 'Backfill complete.' : 'Resume with --after='.$result['after'].'.'));

        return self::SUCCESS;
    }
}
