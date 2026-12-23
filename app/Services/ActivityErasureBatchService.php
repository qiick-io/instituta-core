<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\ActivityErasureBatchData;
use App\Models\ErasureRequest;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Carbon;
use Qiick\Audit\Anonymisation\ActivityAnonymiser;
use Qiick\Audit\Data\ErasureSubjectData;
use Qiick\Audit\Data\MorphReferenceData;
use Qiick\Audit\Models\Activity;
use Qiick\Audit\Services\ActivityChainService;
use Qiick\Audit\Services\AuditConfigService;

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

    public function __construct(private ActivityAnonymiser $anonymiser, private Repository $config) {}

    /** @param array{user_id: string, user_public_id: string, public_ids: list<string>, identifiers: list<string>} $subject See {@see ErasureRequest}. */
    public function erase(#[\SensitiveParameter] array $subject, int $afterId): ActivityErasureBatchData
    {
        $activity = Activity::newConfiguredModel();
        $connection = $activity->getConnection();
        $publicIds = array_map(strtolower(...), [$subject['user_public_id'], ...$subject['public_ids']]);
        // Entries keep the type they were written with, before or after a morph map.
        $references = array_map(
            static fn (string $type): MorphReferenceData => new MorphReferenceData($type, $subject['user_id']),
            array_values(array_unique([(new User)->getMorphClass(), User::class])),
        );
        $person = new ErasureSubjectData($references, AuditConfigService::erasureTombstone($this->config), [...$subject['identifiers'], ...$publicIds]);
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
