<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ErasureRequestStatusEnum;
use App\Models\ErasureRequest;
use App\Models\User;
use App\Services\ActivityErasureBatchService;
use App\Services\ActivityEventLoggerService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use RuntimeException;

/**
 * Erases the next entries of one request and saves how far it got, in one short transaction. It
 * takes the lock of the request only, never the one of access changes. A repeated or overlapping
 * run waits for that lock and continues after the last saved entry.
 */
final readonly class EraseActivityBatchAction
{
    public const string COMPLETED_EVENT = 'erasure.completed';

    public const string SNAPSHOT_UNREADABLE = 'snapshot_unreadable';

    public const string JOB_FAILED = 'job_failed';

    private const int TRANSACTION_ATTEMPTS = 3;

    public function __construct(private ActivityErasureBatchService $batches, private ActivityEventLoggerService $audit) {}

    /** @return bool whether more entries wait */
    public function execute(string $requestId): bool
    {
        try {
            return DB::transaction(fn (): bool => $this->eraseNext($requestId), self::TRANSACTION_ATTEMPTS);
        } catch (PDOException $exception) {
            // Not only QueryException: a deadlock inside the batch arrives as DeadlockException. The message holds the names and addresses that are being erased.
            throw new RuntimeException('The activity erasure could not complete a database operation.', (int) ($exception->errorInfo[1] ?? 0));
        }
    }

    private function eraseNext(string $requestId): bool
    {
        $request = ErasureRequest::query()->whereKey($requestId)->whereNull('completed_at')->lockForUpdate()->first();
        if ($request === null || $request->resume_after?->isFuture()) {
            return false;
        }

        $subject = $request->readableSubject();
        if ($subject === null) {
            $request->forceFill(['status' => ErasureRequestStatusEnum::Failed, 'last_error_code' => self::SNAPSHOT_UNREADABLE])->save();
            Log::critical('An account erasure cannot continue: its snapshot is unreadable with the current APP_KEY and APP_PREVIOUS_KEYS.', ['erasure_request_id' => $request->id]);

            return false;
        }

        $step = $request->steps[ActivityErasureBatchService::STEP] ?? ['last_id' => 0, 'anonymised' => 0, 'held_until' => null];
        $batch = $this->batches->erase($subject, $step['last_id']);
        $anonymised = $step['anonymised'] + $batch->anonymisedRows;
        $heldUntil = min(array_filter([$step['held_until'], $batch->heldUntil?->toDateTimeString()]) ?: [null]);
        $progress = fn (string $status, int $lastId, ?string $heldUntil): array => [
            ...$request->steps, ActivityErasureBatchService::STEP => ['status' => $status, 'last_id' => $lastId, 'anonymised' => $anonymised, 'held_until' => $heldUntil],
        ];

        if ($batch->hasMoreRows) {
            $request->forceFill([
                'status' => ErasureRequestStatusEnum::Running, 'last_error_code' => null, 'resume_after' => null,
                'steps' => $progress('pending', $batch->lastId, $heldUntil),
            ])->save();

            return true;
        }

        if ($heldUntil !== null) {
            // Look at everything again when the first hold ends: others can end or start until then.
            $request->forceFill([
                'status' => ErasureRequestStatusEnum::Pending, 'last_error_code' => null, 'resume_after' => Carbon::parse($heldUntil, 'UTC'),
                'steps' => $progress('pending', 0, null),
            ])->save();

            return false;
        }

        $this->audit->logDurably('security', self::COMPLETED_EVENT, 'Account erasure completed', properties: [
            'erasure_request_id' => $request->id, 'anonymised_entries' => $anonymised,
        ]);
        User::withTrashed()->whereKey($subject['user_id'])->toBase()->update(['erasure_pending_at' => null]);
        $request->forceFill([
            'status' => ErasureRequestStatusEnum::Completed, 'last_error_code' => null, 'resume_after' => null, 'subject' => null,
            'completed_at' => now('UTC'), 'steps' => $progress('done', $batch->lastId, null),
        ])->save();

        return false;
    }
}
