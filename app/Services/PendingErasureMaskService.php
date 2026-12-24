<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\ErasureRequest;
use App\Models\Principal;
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
     * A request whose snapshot no key opens can be about any deleted account, so it covers them all.
     *
     * @return list<PendingErasure>
     */
    public function pending(): array
    {
        $pending = [];
        foreach (ErasureRequest::query()->useWritePdo()->whereNull('completed_at')->get() as $request) {
            $subject = $request->readableSubject();
            [$person, $publicIds] = $subject === null ? $this->anyDeletedAccount() : $this->person($subject);
            $pending[] = ['request' => $request, 'person' => $person, 'publicIds' => $publicIds];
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

        return [new ErasureSubjectData($this->references([$subject['user_id']]), $this->tombstone(), [...$subject['identifiers'], ...$publicIds]), $publicIds];
    }

    /**
     * Everyone an unreadable request can be about: deleted accounts, and principals without access
     * with their keys. That includes people and agents who only lost access, whose entries then show
     * as erased too. It ends when the key is back.
     *
     * @return array{ErasureSubjectData, list<string>}
     */
    private function anyDeletedAccount(): array
    {
        $users = User::onlyTrashed()->useWritePdo()->pluck('public_id', 'id');
        $principals = Principal::query()->useWritePdo()->whereNotNull('deactivated_at')->pluck('id');
        $keys = ApiKey::query()->useWritePdo()->whereIn('owner_principal_id', Principal::query()->whereNotNull('deactivated_at')->select('id'))->pluck('id');
        $publicIds = array_values(array_map(strval(...), [...$users->values(), ...$principals, ...$keys]));

        return [new ErasureSubjectData($this->references(['0', ...array_values(array_map(strval(...), $users->keys()->all()))]), $this->tombstone()), $publicIds];
    }

    /**
     * @param  non-empty-list<string>  $userIds
     * @return list<MorphReferenceData>
     */
    private function references(array $userIds): array
    {
        $references = [];
        foreach (array_unique([(new User)->getMorphClass(), User::class]) as $type) {
            foreach ($userIds as $userId) {
                $references[] = new MorphReferenceData($type, $userId);
            }
        }

        return $references;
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
                // The key of an agent erased by an earlier release can still have the name the person gave it.
                $activity->setRelation('subject', null);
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
                $types = array_values(array_unique(array_column($person->refs, 'type')));
                $userIds = array_values(array_unique(array_column($person->refs, 'id')));
                foreach (['causer', 'subject'] as $role) {
                    $owned->orWhere(static fn (Builder $morph) => $morph->whereNotNull($role.'_id')->whereNotNull($role.'_type')
                        ->whereIn($role.'_type', $types)->whereIn($role.'_id', $userIds));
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
     * Nor is it for old entries: the purge also marks one as anonymised when it only removes the
     * visitor details.
     */
    private static function isScrubbed(stdClass $entry, ErasureRequest $request): bool
    {
        $isWaiting = $request->resume_after?->isFuture() === true;

        return $entry->anonymised_at !== null
            && ($isWaiting || (int) $entry->id <= ($request->steps[ActivityErasureBatchService::STEP]['last_id'] ?? 0))
            && ($entry->retain_until === null || Carbon::parse($entry->retain_until, 'UTC')->isPast())
            && Carbon::parse($entry->created_at, 'UTC')->isAfter(now('UTC')->subDays(config()->integer('audit.security_retention_days')));
    }
}
