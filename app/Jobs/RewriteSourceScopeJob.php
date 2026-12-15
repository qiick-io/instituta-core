<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\RewriteSourceScopeAction;
use App\Models\Source;
use App\Services\SourceSyncService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use PDOException;
use RuntimeException;

/** Resumes an accepted move without replaying rows already in the destination scope. */
final class RewriteSourceScopeJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const int UNIQUE_FOR_SECONDS = 1_800;

    public int $uniqueFor = self::UNIQUE_FOR_SECONDS;

    public int $tries = 30;

    public int $maxExceptions = 5;

    public int $timeout = 240;

    private const int BUSY_DELAY = 60;

    public function __construct(public readonly string $sourceId, public readonly string $rewriteId) {}

    public function uniqueId(): string
    {
        return $this->rewriteId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 120, 240, 480];
    }

    public function handle(SourceSyncService $sync, RewriteSourceScopeAction $rewrite): void
    {
        $lock = $sync->lockFor($this->sourceId);
        if (! $lock->get()) {
            $this->release(self::BUSY_DELAY);

            return;
        }

        try {
            $source = Source::query()->useWritePdo()->where('scope_rewrite_id', $this->rewriteId)->find($this->sourceId);
            if ($source !== null && ! $rewrite->execute($source, $this->rewriteId)) {
                $this->release(self::BUSY_DELAY);
            }
        } catch (PDOException $exception) {
            // A QueryException can include private revision JSON in its message.
            throw new RuntimeException('The database could not finish the source move.', (int) ($exception->errorInfo[1] ?? 0));
        } finally {
            $lock->release();
        }
    }
}
