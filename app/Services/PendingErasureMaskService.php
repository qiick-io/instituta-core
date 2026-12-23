<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Activity;
use App\Models\ErasureRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Qiick\Audit\Anonymisation\ActivityAnonymiser;
use Qiick\Audit\Data\ErasureSubjectData;
use Qiick\Audit\Data\MorphReferenceData;
use Qiick\Audit\Services\AuditConfigService;
use stdClass;

/**
 * Shows the activity of a deleted account as erased from the moment of the deletion, while the job
 * that rewrites the entries is still behind. Every page or file that returns activity text asks here.
 *
 * @phpstan-type PendingErasure array{request: ErasureRequest, person: ErasureSubjectData, publicIds: list<string>}
 */
final class PendingErasureMaskService
{
    /**
     * The open erasures. Read them before the entries: one that completes in between is still masked.
     * A request whose snapshot is unreadable names nobody, so it cannot be masked.
     *
     * @return list<PendingErasure>
     */
    public function pending(): array
    {
        $pending = [];
        foreach (ErasureRequest::query()->useWritePdo()->whereNull('completed_at')->get() as $request) {
            $subject = $request->readableSubject();
            if ($subject !== null) {
                [$person, $publicIds] = $this->person($subject);
                $pending[] = ['request' => $request, 'person' => $person, 'publicIds' => $publicIds];
            }
        }

        return $pending;
    }

    /**
     * The person as the audit package matches them: by the type entries were written with, before or
     * after a morph map, and by the IDs of their account, principals and keys.
     *
     * @param  array{user_id: string, user_public_id: string, public_ids: list<string>, identifiers: list<string>}  $subject
     * @return array{ErasureSubjectData, list<string>}
     */
    public function person(#[\SensitiveParameter] array $subject): array
    {
        $publicIds = array_map(strtolower(...), [$subject['user_public_id'], ...$subject['public_ids']]);
        $references = array_map(
            static fn (string $type): MorphReferenceData => new MorphReferenceData($type, $subject['user_id']),
            array_values(array_unique([(new User)->getMorphClass(), User::class])),
        );

        return [new ErasureSubjectData($references, $this->tombstone(), [...$subject['identifiers'], ...$publicIds]), $publicIds];
    }

    public function tombstone(): string
    {
        return AuditConfigService::erasureTombstone(config());
    }

    /**
     * @param  Collection<array-key, Activity>  $activities
     * @param  list<PendingErasure>  $pending  From before the entries were read. Deletions since then are added.
     */
    public function mask(Collection $activities, array $pending): void
    {
        $pending = [...$pending, ...$this->pending()];
        foreach ($activities as $activity) {
            if ($this->isPending((object) $activity->getAttributes(), $pending)) {
                $activity->forceFill(['description' => $this->tombstone(), 'properties' => [], 'attribute_changes' => []])->syncOriginal();
            }
        }
    }

    /**
     * Whether an entry belongs to one of these people and still holds their data.
     *
     * @param  stdClass  $entry  A row with every column of the activity log.
     * @param  list<PendingErasure>  $pending
     */
    public function isPending(stdClass $entry, array $pending): bool
    {
        return array_any($pending, static fn (array $erasure): bool => ActivityAnonymiser::rowOwnership(
            $entry, $erasure['person'], $erasure['publicIds'], Activity::idColumn('subject_id'), Activity::idColumn('causer_id'),
        ) !== null && ! self::isScrubbed($entry, $erasure['request']));
    }

    /**
     * Leaves the entries of these people out of a text search, which would tell that they match.
     *
     * @param  Builder<Activity>  $query
     * @param  list<PendingErasure>  $pending
     */
    public function excludeFromTextSearch(Builder $query, array $pending): void
    {
        foreach ($pending as ['person' => $person, 'publicIds' => $publicIds]) {
            $query->whereNot(static function (Builder $owned) use ($person, $publicIds): void {
                foreach ($person->refs as $reference) {
                    foreach (['causer', 'subject'] as $role) {
                        $owned->orWhere(static fn (Builder $morph) => $morph->whereNotNull($role.'_id')->whereNotNull($role.'_type')
                            ->where($role.'_type', $reference->type)->where($role.'_id', $reference->id));
                    }
                }
                foreach (['subject_morph_uuid', 'causer_morph_uuid', 'actor_principal_public_id', 'owner_principal_public_id', 'api_key_id', 'api_key_created_by'] as $column) {
                    $owned->orWhere(static fn (Builder $identity) => $identity->whereNotNull($column)->whereIn($column, $publicIds));
                }
            });
        }
    }

    /**
     * The job has passed this entry. While a request waits for a legal hold it has passed them all,
     * and only the held ones still have their text. Once a hold has ended, nothing is certain again.
     */
    private static function isScrubbed(stdClass $entry, ErasureRequest $request): bool
    {
        $isWaiting = $request->resume_after?->isFuture() === true;

        return $entry->anonymised_at !== null
            && ($isWaiting || (int) $entry->id <= ($request->steps[ActivityErasureBatchService::STEP]['last_id'] ?? 0))
            && ($entry->retain_until === null || Carbon::parse($entry->retain_until, 'UTC')->isPast());
    }
}
