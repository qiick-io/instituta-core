<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\EraseActivityBatchAction;
use App\Enums\ErasureRequestStatusEnum;
use App\Models\ErasureRequest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Works through one erasure batch by batch, and hands over to a new job so that other work gets its turn. */
final class EraseActivityJob implements ShouldQueue
{
    use Queueable;

    private const int BUDGET_SECONDS = 30;

    public int $tries = 4;

    /** Well below the `retry_after` of the queue connections (360 seconds by default). */
    public int $timeout = 80;

    public function __construct(public readonly string $erasureRequestId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function handle(EraseActivityBatchAction $batch): void
    {
        $startedAt = hrtime(true);
        while ($batch->execute($this->erasureRequestId)) {
            if (hrtime(true) - $startedAt >= self::BUDGET_SECONDS * 1_000_000_000) {
                self::dispatch($this->erasureRequestId);

                return;
            }
        }
    }

    /** The scheduled resume tries again. Everything erased so far stays erased. */
    public function failed(?Throwable $exception): void
    {
        ErasureRequest::query()->whereKey($this->erasureRequestId)->whereNull('completed_at')->increment('attempts', 1, [
            'status' => ErasureRequestStatusEnum::Failed, 'last_error_code' => EraseActivityBatchAction::JOB_FAILED,
        ]);
        Log::error('An account erasure stopped and will be tried again.', ['erasure_request_id' => $this->erasureRequestId]);
    }
}
