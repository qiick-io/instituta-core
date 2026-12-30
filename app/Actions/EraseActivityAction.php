<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ErasureRequestStatusEnum;
use App\Jobs\EraseActivityJob;
use App\Models\ErasureRequest;
use Qiick\Audit\Erasure\AuditEraser;

/**
 * Removes a person from the activity log after their account is gone. A long history takes minutes,
 * so a queued job does it in batches. Entries under legal hold stay as they are, and the request
 * stays open until the last of those holds has ended.
 */
final readonly class EraseActivityAction
{
    /** An open request that made no progress for this long has lost its job. */
    private const int STALLED_AFTER_MINUTES = 60;

    /**
     * Call it in the transaction that erases the account: the job starts when that commits.
     *
     * @param  list<string>  $publicIds  principals and API keys of the person and their agents
     * @param  list<string>  $contactIdentifiers  verified email and system-recorded IP addresses
     */
    public function execute(string $userId, string $userPublicId, array $publicIds, #[\SensitiveParameter] array $contactIdentifiers): void
    {
        $request = (new ErasureRequest)->forceFill([
            'mode' => AuditEraser::ANONYMISE,
            'status' => ErasureRequestStatusEnum::Pending,
            'steps' => [],
            'subject' => ['user_id' => $userId, 'user_public_id' => $userPublicId, 'public_ids' => $publicIds, 'contact_identifiers' => $contactIdentifiers],
            'requested_at' => now('UTC'),
        ]);
        $request->save();

        EraseActivityJob::dispatch($request->id)->afterCommit();
    }

    /** Continues requests whose hold ended or whose job was lost or failed. An unreadable one needs a person. */
    public function resume(): void
    {
        $open = ErasureRequest::query()->whereNull('completed_at')
            ->where(static fn ($code) => $code->whereNull('last_error_code')->orWhere('last_error_code', '<>', EraseActivityBatchAction::SNAPSHOT_UNREADABLE))
            ->where(static fn ($due) => $due->where('resume_after', '<=', now('UTC'))
                ->orWhere(static fn ($stalled) => $stalled->whereNull('resume_after')->where('updated_at', '<=', now('UTC')->subMinutes(self::STALLED_AFTER_MINUTES))))
            ->pluck('id');

        foreach ($open as $id) {
            EraseActivityJob::dispatch($id);
        }
    }
}
