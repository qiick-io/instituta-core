<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\ErasureRequest;
use App\Models\Principal;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\Audit\Anonymisation\ActivityAnonymiser;
use Qiick\Audit\Audit;
use Qiick\Audit\Data\ErasureSubjectData;
use Qiick\Audit\Data\MorphReferenceData;
use stdClass;

/**
 * Shows the activity of a deleted account as erased from the moment of the deletion, while the job
 * that rewrites the entries is still behind. Every page or file that returns activity text asks here.
 *
 * @phpstan-type PendingErasure array{request: ErasureRequest, person: ErasureSubjectData, publicIds: list<string>}
 *
 * @phpstan-import-type ErasureSubject from ErasureRequest
 */
final class PendingErasureMaskService
{
    public const int ACTIVITY_BATCH_SIZE = 200;

    private const int REQUEST_BATCH = 50;

    private const array PUBLIC_COLUMNS = [
        'subject_morph_uuid', 'causer_morph_uuid', 'actor_principal_public_id',
        'owner_principal_public_id', 'api_key_id', 'api_key_created_by',
    ];

    /**
     * Match pending requests against one bounded page of activity. Historical records can carry
     * the user or key UUID in a raw morph column or in their top-level ownership properties.
     *
     * @param  list<stdClass>  $entries
     * @return iterable<PendingErasure>
     */
    private function pending(array $entries): iterable
    {
        $fallback = null;
        $requests = ErasureRequest::query()->useWritePdo()->whereNull('completed_at')->lazyById(self::REQUEST_BATCH);
        foreach ($requests as $request) {
            $subject = $request->readableSubject();
            [$person, $publicIds] = $subject === null
                ? ($fallback ??= $this->deletedCandidates($entries))
                : $this->person($subject);
            yield ['request' => $request, 'person' => $person, 'publicIds' => $publicIds];
        }
    }

    /**
     * The person as the audit package matches them: by the type entries were written with, before or
     * after a morph map, and by the IDs of their account, principals and keys.
     *
     * @param  ErasureSubject  $subject
     * @return array{ErasureSubjectData, list<string>}
     */
    public function person(#[\SensitiveParameter] array $subject): array
    {
        $publicIds = array_map(strtolower(...), [$subject['user_public_id'], ...$subject['public_ids']]);

        // Legacy snapshots did not record whether their identifiers were verified or system-recorded.
        return [new ErasureSubjectData($this->references([$subject['user_id']]), $this->tombstone(), $subject['contact_identifiers'] ?? []), $publicIds];
    }

    /**
     * An unreadable request may concern any deleted account or inactive principal and its keys.
     * Probe only identifiers that could own the entries in the current page.
     *
     * @param  list<stdClass>  $entries
     * @return array{ErasureSubjectData, list<string>}
     */
    private function deletedCandidates(array $entries): array
    {
        $accountCandidates = [];
        $publicCandidates = [];
        foreach ($entries as $entry) {
            foreach ([$entry->subject_id, $entry->causer_id] as $reference) {
                if (is_scalar($reference) && filter_var($reference, FILTER_VALIDATE_INT) !== false) {
                    $accountCandidates[] = (int) $reference;
                }

                if (is_string($reference) && Str::isUuid($reference)) {
                    $publicCandidates[] = strtolower($reference);
                }
            }

            $properties = json_decode(str_ireplace('\u0000', '\uFFFD', (string) ($entry->properties ?? '')), true);
            foreach (self::PUBLIC_COLUMNS as $column) {
                foreach ([$entry->{$column} ?? null, $properties[$column] ?? null] as $id) {
                    if (is_string($id) && Str::isUuid($id)) {
                        $publicCandidates[] = strtolower($id);
                    }
                }
            }
        }

        $publicCandidates = array_values(array_unique($publicCandidates));
        $users = User::onlyTrashed()->useWritePdo()->where(fn ($query) => $query
            ->whereIn('id', array_values(array_unique($accountCandidates)))->orWhereIn('public_id', $publicCandidates))
            ->pluck('public_id', 'id');
        $inactive = Principal::query()->useWritePdo()->whereNotNull('deactivated_at')->select('id');
        $principals = (clone $inactive)->whereKey($publicCandidates)->pluck('id');
        $keys = ApiKey::query()->useWritePdo()->whereKey($publicCandidates)->whereIn('owner_principal_id', $inactive)->pluck('id');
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
        return Audit::erasureTombstone();
    }

    /**
     * @param  Collection<array-key, Activity>  $activities
     * @param  CarbonInterface|null  $startedAt  When the caller began reading the page.
     */
    public function mask(Collection $activities, ?CarbonInterface $startedAt = null): void
    {
        if ($activities->isEmpty()) {
            return;
        }

        $entries = $activities->mapWithKeys(static fn (Activity $activity): array => [$activity->id => (object) $activity->getAttributes()])->all();
        [$masked, $excluded, $refreshed] = $this->matches($entries, $startedAt ?? now());
        foreach ($activities as $activity) {
            if (isset($refreshed[$activity->id])) {
                $fresh = $refreshed[$activity->id];
                if ($fresh->anonymised_at !== ($entries[$activity->id]->anonymised_at ?? null)) {
                    $activity->setRelation('causer', null);
                    $activity->setRelation('subject', null);
                }

                $activity->setRawAttributes([...$activity->getAttributes(), ...(array) $fresh], true);
            }

            if (isset($masked[$activity->id])) {
                $activity->forceFill(['description' => $this->tombstone(), 'properties' => [], 'attribute_changes' => []])->syncOriginal();
                // The key of an agent erased by an earlier release can still have the name the person gave it.
                $activity->setRelation('subject', null);
            }

            if (isset($excluded[$activity->id])) {
                $activity->setAttribute('erasure_search_excluded', true);
            }
        }
    }

    /**
     * A request that finishes after the page read clears its encrypted snapshot. Re-read only
     * that page's entries from the primary when this happens so a stale description cannot leave.
     *
     * @param  array<array-key, stdClass>  $entries
     * @return array{array<array-key, true>, array<array-key, true>, array<array-key, stdClass>}
     */
    public function matches(array $entries, CarbonInterface $startedAt): array
    {
        $masked = $excluded = [];
        if ($entries === []) {
            return [$masked, $excluded, []];
        }

        foreach ($this->pending(array_values($entries)) as ['request' => $request, 'person' => $person, 'publicIds' => $publicIds]) {
            foreach ($entries as $id => $entry) {
                if (! isset($masked[$id]) && ActivityAnonymiser::concernsPerson($entry, $person, $publicIds) && ! self::isScrubbed($entry, $request)) {
                    $masked[$id] = true;
                }

                if (! isset($excluded[$id]) && self::belongsToSearchSubject($entry, $person, $publicIds)) {
                    $excluded[$id] = true;
                }
            }
        }

        $refreshed = [];
        if (ErasureRequest::query()->useWritePdo()->where('completed_at', '>=', $startedAt->copy()->startOfSecond())->exists()) {
            $refreshed = DB::table('activity_log')->useWritePdo()->whereIn('id', array_keys($entries))->get()->keyBy('id')->all();
            $masked += array_fill_keys(array_keys(array_diff_key($entries, $refreshed)), true);
            foreach ($refreshed as $id => $entry) {
                if ($entry->description !== $entries[$id]->description) {
                    $excluded[$id] = true;
                }
            }
        }

        return [$masked, $excluded + $masked, $refreshed];
    }

    /** @param list<string> $publicIds */
    private static function belongsToSearchSubject(stdClass $entry, ErasureSubjectData $person, array $publicIds): bool
    {
        foreach ($person->refs as $ref) {
            if (($entry->causer_type === $ref->type && (string) $entry->causer_id === $ref->id)
                || ($entry->subject_type === $ref->type && (string) $entry->subject_id === $ref->id)) {
                return true;
            }
        }

        foreach (self::PUBLIC_COLUMNS as $column) {
            $value = $entry->{$column} ?? null;
            if (is_string($value) && in_array(strtolower($value), $publicIds, true)) {
                return true;
            }
        }

        return false;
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
