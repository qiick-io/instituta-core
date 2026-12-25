<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ErasureRequest;
use Qiick\Audit\Anonymisation\ActivityAnonymiser;
use Qiick\Audit\Data\ErasureBatchData;

/**
 * Scrubs a bounded number of a person's activity entries with the rules of qiick/laravel-audit, which
 * commits them with the signed proof of exactly those entries.
 */
final readonly class ActivityErasureBatchService
{
    public const int BATCH_SIZE = 500;

    /** The name of this step in a request. */
    public const string STEP = 'qiick/laravel-audit';

    public function __construct(private ActivityAnonymiser $anonymiser, private PendingErasureMaskService $people) {}

    /** @param array{user_id: string, user_public_id: string, public_ids: list<string>, identifiers: list<string>} $subject See {@see ErasureRequest}. */
    public function erase(#[\SensitiveParameter] array $subject, int $afterId): ErasureBatchData
    {
        [$person, $publicIds] = $this->people->person($subject);

        return $this->anonymiser->anonymiseBatch($person, $publicIds, $afterId, self::BATCH_SIZE);
    }
}
