<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\ActivityErasureBatchData;
use App\Models\ErasureRequest;
use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Carbon;
use Qiick\Audit\Anonymisation\ActivityAnonymiser;
use Qiick\Audit\Models\Activity;
use Qiick\Audit\Services\ActivityChainService;

/**
 * Scrubs a bounded number of a person's activity entries with the rules of qiick/laravel-audit, and
 * writes the signed proof of exactly those entries. The caller holds the transaction: an entry must
 * never be seen without its proof, or `audit:verify` reports it as tampered with.
 *
 * shortcut: AuditEraser rewrites everything in one transaction, so this calls the row scrubber inside
 * the package. Replace it when the package erases in batches.
 */
final readonly class ActivityErasureBatchService
{
    public const int BATCH_SIZE = 500;

    /** The name of this step in a request. */
    public const string STEP = 'qiick/laravel-audit';

    public function __construct(private ActivityAnonymiser $anonymiser, private PendingErasureMaskService $people, private Repository $config) {}

    /** @param array{user_id: string, user_public_id: string, public_ids: list<string>, identifiers: list<string>} $subject See {@see ErasureRequest}. */
    public function erase(#[\SensitiveParameter] array $subject, int $afterId): ActivityErasureBatchData
    {
        $activity = Activity::newConfiguredModel();
        $connection = $activity->getConnection();
        [$person, $publicIds] = $this->people->person($subject);
        $startedAt = $activity->fromDateTime(Carbon::now('UTC'));

        /** @var array{ids: list<int>, erased: list<string>, kept: list<int>} $batch */
        $batch = Closure::bind(function () use ($activity, $person, $publicIds, $afterId): array {
            $candidates = $this->candidateQuery($activity, $person, $publicIds, null);
            $keys = $this->personalKeys();
            $batch = ['ids' => [], 'erased' => [], 'kept' => []];
            foreach ((clone $candidates)->where('id', '>', $afterId)->orderBy('id')->limit(ActivityErasureBatchService::BATCH_SIZE)->get() as $entry) {
                $batch['ids'][] = (int) $entry->id;
                $counts = $this->scrubCandidate($activity, $candidates, $entry, $person, $publicIds, $keys, $person->identifiers, false);
                if ($counts !== null) {
                    $counts['anonymised'] === 1 ? $batch['erased'][] = $entry->public_id : $batch['kept'][] = (int) $entry->id;
                }
            }

            return $batch;
        }, $this->anonymiser, ActivityAnonymiser::class)();

        if ($batch['erased'] !== []) {
            ActivityChainService::recordErasure($connection, $activity->getTable(), $this->config, $batch['erased']);
        }

        // Compared with the start, so a hold that ends during the batch is looked at again.
        $heldUntil = $batch['kept'] === [] ? null : $connection->table($activity->getTable())->useWritePdo()
            ->whereIn('id', $batch['kept'])->where('retain_until', '>', $startedAt)->min('retain_until');

        return new ActivityErasureBatchData(
            lastId: $batch['ids'] === [] ? $afterId : max($batch['ids']),
            anonymised: count($batch['erased']),
            heldUntil: is_string($heldUntil) ? Carbon::parse($heldUntil, 'UTC') : null,
            hasMore: count($batch['ids']) === self::BATCH_SIZE,
        );
    }
}
