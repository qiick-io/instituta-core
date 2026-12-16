<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\RewriteSourceScopeAction;
use App\Exceptions\SourceScopeRewriteException;
use App\Models\Source;
use App\Services\SourceSyncService;
use App\Services\SourceWritePressureService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use PDOException;
use RuntimeException;
use Throwable;

/** Resumes an accepted move without replaying rows already in the destination scope. */
final class RewriteSourceScopeJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const int STALE_AFTER_SECONDS = 1_800;

    public const int UNIQUE_FOR_SECONDS = 3_600;

    public int $uniqueFor = self::UNIQUE_FOR_SECONDS;

    public int $tries = 30;

    public int $maxExceptions = 5;

    public int $timeout = 240;

    private const int BUSY_DELAY = 60;

    private const int MAX_DEFERRALS = 12;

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
            $this->defer('source_busy');

            return;
        }

        try {
            $source = Source::query()->useWritePdo()->where('scope_rewrite_id', $this->rewriteId)
                ->whereNull('scope_rewrite_failed_reason')->find($this->sourceId);
            if ($source !== null && ! $rewrite->execute($source, $this->rewriteId)) {
                $this->defer('database_busy');
            }
        } catch (SourceScopeRewriteException $exception) {
            if ($exception->reason === SourceScopeRewriteException::ROWS_REMAIN) {
                $this->defer($exception->reason);
            } else {
                $this->fail($exception);
            }
        } catch (PDOException $exception) {
            if (app(SourceWritePressureService::class)->isResourceLimit($exception)) {
                $this->defer('database_busy');

                return;
            }

            // A QueryException can include private revision JSON in its message.
            throw new RuntimeException('The database could not finish the source move.', (int) ($exception->errorInfo[1] ?? 0));
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $reason = $exception instanceof SourceScopeRewriteException ? $exception->reason : 'move_worker_failed';
        Log::error('Source move failed.', ['source_id' => $this->sourceId, 'rewrite_id' => $this->rewriteId, 'reason' => $reason]);
        Source::query()->whereKey($this->sourceId)->where('scope_rewrite_id', $this->rewriteId)
            ->whereNull('scope_rewrite_failed_reason')->update(['scope_rewrite_failed_reason' => $reason]);
    }

    private function defer(string $reason): void
    {
        $move = Source::query()->useWritePdo()->whereKey($this->sourceId)->where('scope_rewrite_id', $this->rewriteId)
            ->whereNull('scope_rewrite_failed_reason');
        if ($move->increment('scope_rewrite_deferrals') === 0) {
            return;
        }

        $deferrals = (int) $move->value('scope_rewrite_deferrals');
        Log::warning('Source move deferred.', [
            'source_id' => $this->sourceId, 'rewrite_id' => $this->rewriteId, 'reason' => $reason, 'deferrals' => $deferrals,
        ]);
        if ($deferrals >= self::MAX_DEFERRALS) {
            $this->fail(new SourceScopeRewriteException(match ($reason) {
                'database_busy' => 'move_database_busy',
                SourceScopeRewriteException::ROWS_REMAIN => $reason,
                default => 'move_source_busy',
            }));

            return;
        }

        $this->release(self::BUSY_DELAY);
    }
}
