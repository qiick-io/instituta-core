<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\EmbedAgentLessonAction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** Index an approved revision after publication, leaving failed work to the bounded backfill. */
final class EmbedAgentLessonJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 45;

    public function __construct(public string $lessonId, public string $revisionId) {}

    public function handle(EmbedAgentLessonAction $embed): void
    {
        $result = $embed->execute($this->lessonId, $this->revisionId);
        if ($result['requests'] > 0) {
            Log::info('brain.lesson_embedding', $result);
        }

        if ($result['failures'] > 0) {
            throw new RuntimeException('An approved lesson could not be embedded. Retry it with the lesson backfill.');
        }
    }
}
