<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Data\LessonDecisionAnswerData;
use App\Data\McpReviewActorData;
use App\Data\UpdateProposalStatusData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\ReviewBlockEnum;
use App\Enums\ReviewDecisionEnum;
use App\Enums\ReviewDecisionPurposeEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Enums\ReviewEntryResultEnum;
use App\Exceptions\ContractException;
use App\Exceptions\ProposerRefusedException;
use App\Exceptions\ReviewDecisionDeadlineReachedException;
use App\Exceptions\ReviewEntryInterruptedException;
use App\Jobs\ProcessReviewDecisionsJob;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\ReviewDecisionEntry;
use App\Models\ReviewDecisionSet;
use App\Models\User;
use App\Notifications\ReviewDecisionsUnappliedNotification;
use App\Services\ActivityEventLoggerService;
use App\Services\AdminChangeService;
use App\Services\AgentLessonDecisionService;
use App\Services\AgentLessonService;
use App\Services\Authorization\BrainAuthorizationMemoService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\BrainRequestScopeService;
use App\Services\CredentialLockService;
use App\Services\LessonReviewScopeService;
use App\Services\Mcp\McpActingCredentialService;
use App\Services\Mcp\McpAdminAccessService;
use App\Services\Mcp\McpDatabaseBudgetService;
use App\Services\Mcp\McpGapReviewService;
use App\Services\Mcp\McpProposalReviewService;
use App\Services\Mcp\McpReviewAccessService;
use App\Services\NativePublishingPolicyService;
use App\Services\ProposalContentScreeningService;
use App\Services\ReviewDecisionSetService;
use App\Services\StepUp\InstitutaStepUpService;
use Illuminate\Contracts\Database\LostConnectionDetector;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Qiick\Access\AccessAuthorityLockService;
use Throwable;

/**
 * Applies a decision set after the person who created its key confirmed it (#784, #812). Every entry
 * goes through the same action as a decision, an invitation, a role or a setting on its own page.
 *
 * The identity proof and review selection commit together. The worker first checks the list,
 * then commits each decision with its result. Administrative changes keep their snapshot transaction.
 *
 * @phpstan-import-type LessonDraft from AgentLessonDecisionService
 */
final readonly class ConfirmReviewDecisionsAction
{
    // A 76-lesson set publishes four vault versions, each with one membership copy.
    public const int CHUNK_SIZE = 20;

    /**
     * A chunk holds the organisation row, which every MCP audit, session and lesson delivery references by
     * foreign key. Commit before MCP's lock wait runs out and continue with the rest in the next chunk.
     */
    private const int CHUNK_LOCK_MILLISECONDS = McpDatabaseBudgetService::MYSQL_LOCK_LIMIT_SECONDS * 500;

    private const int MAX_ENTRY_ATTEMPTS = 3;

    /** A redelivery can reclaim the entry after the longest possible worker attempt. */
    private const int ENTRY_LEASE_SECONDS = 180;

    public function __construct(
        private ReviewDecisionSetService $sets,
        private McpReviewAccessService $access,
        private McpGapReviewService $gaps,
        private BrainRequestScopeService $scopes,
        private BrainPerimeterActorResolverService $actors,
        private NativePublishingPolicyService $publishing,
        private CredentialLockService $locks,
        private InstitutaStepUpService $stepUp,
        private UpdateProposalStatusAction $decideProposal,
        private ApplyGapReviewDecisionAction $decideGap,
        private ActivityEventLoggerService $activity,
        private McpAdminAccessService $adminAccess,
        private AdminChangeService $changes,
        private ApplyAdminChangeAction $applyChange,
        private McpActingCredentialService $credentials,
        private LessonReviewScopeService $lessonScope,
    ) {}

    /**
     * @param  list<string>  $tickedEntryIds
     * @param  array<string, LessonDecisionAnswerData>  $lessonAnswers  By entry ID, for each lesson the person approves.
     * @param  bool  $hasConfirmedIdentity  The request consumed a proof bound to this set and these entries.
     *
     * @throws ContractException
     */
    public function execute(ReviewDecisionSet $set, User $person, array $tickedEntryIds, bool $hasConfirmedIdentity, #[\SensitiveParameter] array $lessonAnswers = []): ReviewDecisionSet
    {
        if ($set->user_id !== $person->id || ! $this->stepUp->allowsBrowserSession(request()) || auth('web')->id() !== $person->id) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Only the signed-in person who asked for these decisions can confirm them.');
        }

        $connection = DB::connection();
        AccessAuthorityLockService::assertCommittedIsolation($connection);

        return $connection->transaction(function () use ($connection, $set, $person, $tickedEntryIds, $hasConfirmedIdentity, $lessonAnswers): ReviewDecisionSet {
            AccessAuthorityLockService::acquire($connection);
            $keys = $this->lockCredentials($set, $person, []);
            Organisation::query()->lockForUpdate()->findOrFail($set->organisation_id);
            // Access read before the locks is not evidence any more.
            BrainAuthorizationMemoService::advance(request());
            $locked = ReviewDecisionSet::query()->lockForUpdate()->findOrFail($set->id);
            if (! $locked->isWaiting()) {
                return $locked;
            }
            if (! $hasConfirmedIdentity) {
                throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Confirm your identity to apply these decisions.');
            }

            // Nobody but the person prepared a list in the browser, so there is no key to check.
            $actor = $locked->is_prepared_in_browser ? null : $this->actor($locked, $keys[$locked->api_key_id ?? ''] ?? throw $this->inactiveKey(), $person);
            $perimeter = $actor->personPerimeter ?? $this->browserPerimeter($locked, $person);
            if ($locked->purpose === ReviewDecisionPurposeEnum::Review) {
                return $this->queue($locked, $person, $tickedEntryIds, $lessonAnswers);
            }

            $this->changes->assertCurrentSnapshot($locked->organisation_id, $person, array_values($locked->entries()->get()->all()));
            $live = $this->sets->live($locked, $perimeter, $person);
            $ticked = array_values(array_filter($live, static fn (array $candidate): bool => in_array($candidate['entry']->id, $tickedEntryIds, true)));
            if ($ticked === [] || count($ticked) !== count($tickedEntryIds)) {
                throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Select entries of this decision set.');
            }

            if ($this->isStale($locked, $actor, $live, $ticked)) {
                $locked->forceFill(['state' => ReviewDecisionSetStateEnum::Stale])->save();
                $this->forgetChanges($locked);
                $this->record($locked, $person, []);

                return $locked;
            }

            $applied = [];
            foreach ($live as ['entry' => $entry]) {
                $isTicked = in_array($entry->id, $tickedEntryIds, true);
                $entry->forceFill($isTicked ? $this->apply($perimeter, $person, $entry, $locked->api_key_id) : ['result' => ReviewEntryResultEnum::Unticked])->save();
                if ($entry->result === ReviewEntryResultEnum::Applied) {
                    $applied[] = $entry;
                }
                // A decision can change what the next one may read.
                BrainAuthorizationMemoService::advance(request());
            }

            $locked->forceFill(['state' => ReviewDecisionSetStateEnum::Confirmed, 'confirmed_at' => now()])->save();
            $this->record($locked, $person, $applied);
            $this->forgetChanges($locked);

            return $locked;
        });
    }

    /**
     * Record only the proof-bound inputs. The job checks the live proposal and key before any write.
     *
     * @param  list<string>  $tickedEntryIds
     * @param  array<string, LessonDecisionAnswerData>  $lessonAnswers
     */
    private function queue(ReviewDecisionSet $set, User $person, array $tickedEntryIds, #[\SensitiveParameter] array $lessonAnswers): ReviewDecisionSet
    {
        $selected = array_fill_keys($tickedEntryIds, true);
        $entries = $set->entries()->get()->filter(static fn (ReviewDecisionEntry $entry): bool => isset($selected[$entry->id]));
        if ($entries->isEmpty() || $entries->count() !== count($tickedEntryIds)) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Select entries of this decision set.');
        }

        $approvedLessonIds = Proposal::query()->useWritePdo()->whereKey($entries->where('decision', ReviewDecisionEnum::Approve)->pluck('proposal_id')->filter()->all())
            ->where('path', 'like', AgentLessonService::PATH_PREFIX.'%')->pluck('id')->flip();
        $confirmation = [];
        foreach ($entries as $entry) {
            $confirmation[$entry->id] = null;
            if ($approvedLessonIds->has($entry->proposal_id ?? '')) {
                $answer = $lessonAnswers[$entry->id] ?? null;
                if ($answer?->isComplete() !== true) {
                    throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Say for each lesson you approve whether it removes a check or step, and explain any removal.');
                }

                if ($answer->isRemovingCheck) {
                    app(ProposalContentScreeningService::class)->assertNoInlineCredentials([(string) $answer->note]);
                }

                $confirmation[$entry->id] = ['is_removing_check' => $answer->isRemovingCheck, 'note' => $answer->isRemovingCheck ? $answer->note : null];
            }
        }

        $set->forceFill(['state' => ReviewDecisionSetStateEnum::Queued, 'confirmed_at' => now(), 'confirmation' => $confirmation])->save();
        $event = 'review.decisions_confirmed';
        $this->activity->logDurably('brain', $event, $event, $person, [
            ...$this->auditContext($set),
            'confirmed_at' => $set->confirmed_at?->toIso8601String(),
            'selected_count' => count($confirmation),
            'entries_count' => $set->entries_count,
        ]);
        DB::afterCommit(static function () use ($set): void {
            rescue(static function () use ($set): void {
                ProcessReviewDecisionsJob::dispatch($set->id);
            });
        });

        return $set;
    }

    /**
     * A job handles a bounded number of entries. Committed results are the checkpoint; a redelivery
     * starts at the remaining entries, even if the previous worker died after committing a decision.
     */
    public function processChunk(string $setId): bool
    {
        $set = ReviewDecisionSet::query()->useWritePdo()->find($setId);
        if ($set === null || ! $set->isApplying()) {
            return false;
        }
        if ($set->hasReachedApplicationDeadline()) {
            $this->finishExpired($set);

            return false;
        }

        if ($set->state === ReviewDecisionSetStateEnum::Queued) {
            $this->withReviewLocks($set, null, function (ReviewDecisionSet $locked, User $person, array $keys): void {
                if ($locked->state !== ReviewDecisionSetStateEnum::Queued) {
                    return;
                }

                try {
                    [$actor, $perimeter] = $this->reviewer($locked, $person, $keys);
                } catch (ContractException $exception) {
                    $this->failPending($locked, $exception->errorCode->value);
                    $this->finish($locked, $person, ReviewDecisionSetStateEnum::Stale);

                    return;
                }

                $live = $this->actors->forRecipient($person, fn (): array => $this->sets->live($locked, $perimeter, $person));
                $confirmation = $locked->confirmation ?? [];
                $ticked = array_filter($live, static fn (array $candidate): bool => array_key_exists($candidate['entry']->id, $confirmation));
                if ($this->isStale($locked, $actor, $live, array_values($ticked))) {
                    $this->finish($locked, $person, ReviewDecisionSetStateEnum::Stale);

                    return;
                }

                $locked->forceFill(['state' => ReviewDecisionSetStateEnum::Processing])->save();
            });
        }

        $entries = $set->entries()->useWritePdo()->whereNull('result')->limit(self::CHUNK_SIZE)->get();
        $reserved = [];
        foreach ($entries as $entry) {
            $attempt = $this->reserveEntryAttempt($set, $entry);
            if ($attempt === null) {
                // A different delivery owns the next entry and will continue the list.
                if ($reserved === []) {
                    return false;
                }

                break;
            }
            if ($attempt !== false) {
                $reserved[$entry->id] = [$entry, $attempt];
            }
        }

        if ($reserved !== []) {
            $this->applyReserved($set, $reserved);
        }

        return $this->withReviewLocks($set, null, function (ReviewDecisionSet $locked, User $person): bool {
            if ($locked->state !== ReviewDecisionSetStateEnum::Processing) {
                return false;
            }
            if ($locked->entries()->whereNull('result')->exists()) {
                return true;
            }

            $this->finish($locked, $person, ReviewDecisionSetStateEnum::Confirmed);

            return false;
        }, shouldLockProposers: false) ?? false;
    }

    /**
     * The reserved entries apply in one transaction, so their publications share one new vault version. A failure
     * other than a refusal rolls them all back. They then apply one at a time, so only the entry that fails uses
     * up its attempts.
     *
     * @param  array<string, array{ReviewDecisionEntry, int}>  $reserved
     */
    private function applyReserved(ReviewDecisionSet $set, array $reserved): void
    {
        try {
            // Only the proposers of the reserved entries are locked, not those of the whole set.
            $proposalIds = array_values(array_filter(array_map(static fn (array $reservation): ?string => $reservation[0]->proposal_id, $reserved)));
            $this->withReviewLocks($set, null, function (ReviewDecisionSet $locked, User $person, array $keys) use ($reserved): void {
                PublishVaultSnapshotAction::batch(function () use ($locked, $person, $keys, $reserved): void {
                    // shortcut: one slow entry can still hold the lock past the MCP wait, split the entry's work if that shows in production.
                    $deadline = now()->addMilliseconds(self::CHUNK_LOCK_MILLISECONDS);
                    $isFirst = true;
                    foreach ($reserved as $entryId => [$entry, $attempt]) {
                        if (! $isFirst && now()->gte($deadline)) {
                            // Left for the next chunk: the claim is returned in this commit, so a crash cannot charge an untouched entry.
                            $this->returnInterruptedAttempt($entryId, $attempt);

                            continue;
                        }
                        $isFirst = false;
                        $current = $locked->entries()->whereNull('result')->lockForUpdate()->find($entry->id);
                        if ($current?->processing_attempts === $attempt) {
                            $this->processEntry($locked, $person, $keys, $current);
                            // A decision can change what the next entry may read, as a separate transaction would.
                            BrainAuthorizationMemoService::advance(request());
                        }
                    }
                });
                $this->assertApplicationTimeRemains($locked);
                $locked->touch();
            }, proposalIds: $proposalIds);

            return;
        } catch (ReviewDecisionDeadlineReachedException) {
            $this->finishExpired($set);

            return;
        } catch (Throwable $exception) {
            if ($this->isLostConnection($exception)) {
                $this->interrupted(array_map(static fn (array $reservation): int => $reservation[1], $reserved), $exception);
            }
        }

        while ($reserved !== []) {
            [$entry, $attempt] = array_shift($reserved);
            try {
                $this->withReviewLocks($set, $entry, function (ReviewDecisionSet $locked, User $person, array $keys, ?ReviewDecisionEntry $currentEntry) use ($attempt): void {
                    if ($currentEntry?->processing_attempts === $attempt) {
                        $this->processEntry($locked, $person, $keys, $currentEntry);
                        $this->assertApplicationTimeRemains($locked);
                        $locked->touch();
                    }
                });
            } catch (ReviewDecisionDeadlineReachedException) {
                $this->finishExpired($set);

                return;
            } catch (Throwable $exception) {
                // The entries this delivery did not reach go back untouched.
                $untouched = array_map(static fn (array $reservation): int => $reservation[1], $reserved);
                if ($this->isLostConnection($exception)) {
                    $this->interrupted([$entry->id => $attempt, ...$untouched], $exception);
                }

                $this->releaseEntryAttempt($entry, $attempt, $exception, $untouched);
            }
        }
    }

    private function isLostConnection(Throwable $exception): bool
    {
        return app(LostConnectionDetector::class)->causedByLostConnection($exception->getPrevious() ?? $exception);
    }

    /**
     * A lost connection says nothing about the entries, so they get their attempts back.
     *
     * @param  array<string, int>  $attempts  By entry ID.
     */
    private function interrupted(array $attempts, Throwable $exception): never
    {
        $unreturned = [];
        foreach ($attempts as $entryId => $attempt) {
            if (! rescue(function () use ($entryId, $attempt): bool {
                $this->returnInterruptedAttempt($entryId, $attempt);

                return true;
            }, false, report: false)) {
                $unreturned[$entryId] = $attempt;
            }
        }

        throw new ReviewEntryInterruptedException($unreturned, $exception);
    }

    /** The scheduler can settle a missed deadline while the queue is unavailable. */
    public function finishExpired(ReviewDecisionSet $set): void
    {
        $this->withReviewLocks($set, null, static fn (): null => null, shouldLockProposers: false);
    }

    /** Roll back an in-flight write if the deadline passed before it could commit. */
    private function assertApplicationTimeRemains(ReviewDecisionSet $set): void
    {
        if ($set->hasReachedApplicationDeadline()) {
            throw new ReviewDecisionDeadlineReachedException;
        }
    }

    /**
     * The claim commits before applying. A worker killed during publication still used one
     * attempt. The result and publication commit together in the subsequent transaction.
     *
     * @return int|false|null The attempt number, false if settled, or null while another worker holds its lease.
     */
    private function reserveEntryAttempt(ReviewDecisionSet $set, ReviewDecisionEntry $entry): int|false|null
    {
        return DB::transaction(function () use ($set, $entry): int|false|null {
            $locked = ReviewDecisionSet::query()->lockForUpdate()->find($set->id);
            if ($locked?->state !== ReviewDecisionSetStateEnum::Processing || $locked->hasReachedApplicationDeadline()) {
                return false;
            }

            $current = $locked->entries()->whereNull('result')->lockForUpdate()->find($entry->id);
            if ($current === null) {
                return false;
            }
            if ($current->processing_started_at?->gt(now()->subSeconds(self::ENTRY_LEASE_SECONDS))) {
                return null;
            }
            if ($current->processing_attempts >= self::MAX_ENTRY_ATTEMPTS) {
                $locked->entries()->whereKey($current->id)->reorder()->update($this->exhaustedEntry());
                $locked->touch();

                return false;
            }

            $attempt = $current->processing_attempts + 1;
            $locked->entries()->whereKey($current->id)->reorder()->update([
                'processing_attempts' => $attempt,
                'processing_started_at' => now(),
            ]);

            return $attempt;
        });
    }

    /** The worker retries this when the database was still unreachable after a lost connection. */
    public function returnInterruptedAttempt(string $entryId, int $attempt): void
    {
        ReviewDecisionEntry::query()->whereKey($entryId)->whereNull('result')->where('processing_attempts', $attempt)
            ->update(['processing_attempts' => $attempt - 1, 'processing_started_at' => null]);
    }

    /** @param array<string, int> $untouched Later reserved entries that this delivery did not reach, by entry ID. */
    private function releaseEntryAttempt(ReviewDecisionEntry $entry, int $attempt, Throwable $exception, array $untouched = []): void
    {
        foreach ($untouched as $entryId => $untouchedAttempt) {
            $this->returnInterruptedAttempt($entryId, $untouchedAttempt);
        }

        $isExhausted = $attempt >= self::MAX_ENTRY_ATTEMPTS;
        $remaining = ReviewDecisionEntry::query()->whereKey($entry->id)->whereNull('result')->where('processing_attempts', $attempt);
        $released = $remaining->update($isExhausted ? $this->exhaustedEntry() : ['processing_started_at' => null]);
        if ($released !== 0 && ! $isExhausted) {
            throw $exception;
        }
        if ($released !== 0) {
            ReviewDecisionSet::query()->whereKey($entry->review_decision_set_id)->where('state', ReviewDecisionSetStateEnum::Processing)->touch();
        }

        report($exception);
    }

    /** @return array{result: ReviewEntryResultEnum, reason: string, processing_started_at: null} */
    private function exhaustedEntry(): array
    {
        return ['result' => ReviewEntryResultEnum::Failed, 'reason' => 'processing_attempts_exhausted', 'processing_started_at' => null];
    }

    /** A worker-only failure must leave every entry the person unticked open. */
    private function failPending(ReviewDecisionSet $set, string $reason): int
    {
        $pending = $set->entries()->whereNull('result')->reorder();
        try {
            $selectedIds = array_keys($set->confirmation ?? []);
            (clone $pending)->whereNotIn('id', $selectedIds)->update([
                'result' => ReviewEntryResultEnum::Unticked,
                'processing_started_at' => null,
            ]);
        } catch (DecryptException $exception) {
            report($exception);
        }

        return $pending->update(['result' => ReviewEntryResultEnum::Failed, 'reason' => $reason, 'processing_started_at' => null]);
    }

    /**
     * @template TResult
     *
     * @param  \Closure(ReviewDecisionSet, User, array<string, ApiKey>, ?ReviewDecisionEntry): TResult  $write
     * @param  list<string>|null  $proposalIds  The proposals whose credentials to lock, instead of the entry's or the whole set's.
     * @return TResult|null
     */
    private function withReviewLocks(ReviewDecisionSet $set, ?ReviewDecisionEntry $entry, \Closure $write, bool $shouldLockProposers = true, ?array $proposalIds = null): mixed
    {
        $connection = DB::connection();
        AccessAuthorityLockService::assertCommittedIsolation($connection);

        return $connection->transaction(function () use ($set, $entry, $write, $shouldLockProposers, $proposalIds, $connection): mixed {
            AccessAuthorityLockService::acquire($connection);
            $person = User::query()->useWritePdo()->find($set->user_id);

            $proposalIds = match (true) {
                ! $shouldLockProposers => [],
                $proposalIds !== null => $proposalIds,
                $entry === null => null,
                $entry->proposal_id === null => [],
                default => [$entry->proposal_id],
            };
            $keys = $person === null ? [] : $this->lockCredentials($set, $person, $proposalIds);
            if (Organisation::query()->lockForUpdate()->find($set->organisation_id) === null) {
                return null;
            }

            BrainAuthorizationMemoService::advance(request());
            $locked = ReviewDecisionSet::query()->lockForUpdate()->find($set->id);
            if ($locked === null || ! $locked->isApplying()) {
                return null;
            }
            if ($locked->hasReachedApplicationDeadline()) {
                $hasUnapplied = $this->failPending($locked, 'approval_deadline_elapsed') > 0;
                $this->finish($locked, $person, $hasUnapplied ? ReviewDecisionSetStateEnum::Unapplied : ReviewDecisionSetStateEnum::Confirmed);
                // Persist in the same commit as the outcome, without relying on the stalled worker.
                if ($hasUnapplied && $person !== null) {
                    $person->notifyNow(new ReviewDecisionsUnappliedNotification($locked));
                }

                return null;
            }
            if ($person === null) {
                $this->failPending($locked, 'reviewer_unavailable');
                $this->finish($locked, null, ReviewDecisionSetStateEnum::Confirmed);

                return null;
            }

            $currentEntry = $entry === null ? null : $locked->entries()->whereNull('result')->lockForUpdate()->find($entry->id);

            return $write($locked, $person, $keys, $currentEntry);
        });
    }

    /** @param array<string, ApiKey> $keys */
    private function processEntry(ReviewDecisionSet $set, User $person, array $keys, ?ReviewDecisionEntry $entry): void
    {
        if ($entry === null || $set->state !== ReviewDecisionSetStateEnum::Processing) {
            return;
        }

        $confirmation = $set->confirmation ?? [];
        if (! array_key_exists($entry->id, $confirmation)) {
            $entry->forceFill(['result' => ReviewEntryResultEnum::Unticked, 'processing_started_at' => null])->save();

            return;
        }

        try {
            [$actor, $perimeter] = $this->reviewer($set, $person, $keys);
        } catch (ContractException $exception) {
            $entry->forceFill(['result' => ReviewEntryResultEnum::Failed, 'reason' => $exception->errorCode->value, 'processing_started_at' => null])->save();

            return;
        }

        $live = $this->actors->forRecipient($person, fn (): array => $this->sets->live($set, $perimeter, $person, [$entry->id]));
        $reason = $this->blockedReasons($actor, $live)[$entry->id] ?? null;
        if ($reason !== null && ! $reason->isProposerGone()) {
            $entry->forceFill(['result' => ReviewEntryResultEnum::Failed, 'reason' => $reason->value, 'processing_started_at' => null])->save();

            return;
        }

        $this->assertApplicationTimeRemains($set);
        $answer = $confirmation[$entry->id];
        $result = $this->actors->forRecipient($person, fn (): array => $this->apply(
            $perimeter, $person, $entry, $set->api_key_id, $live[0]['lesson'] ?? null,
            $answer === null ? null : new LessonDecisionAnswerData($answer['is_removing_check'], $answer['note']),
            $set,
            $actor,
        ));
        $entry->forceFill([...$result, 'processing_started_at' => null])->save();
    }

    /**
     * @param  array<string, ApiKey>  $keys
     * @return array{McpReviewActorData|null, PerimeterData}
     */
    private function reviewer(ReviewDecisionSet $set, User $person, array $keys): array
    {
        if (! $person->is_active) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'The reviewer is no longer active.');
        }

        $actor = $set->is_prepared_in_browser ? null : $this->actor($set, $keys[$set->api_key_id ?? ''] ?? throw $this->inactiveKey(), $person);

        return [$actor, $actor->personPerimeter ?? $this->browserPerimeter($set, $person)];
    }

    private function finish(ReviewDecisionSet $set, ?User $person, ReviewDecisionSetStateEnum $state): void
    {
        $set->forceFill(['state' => $state, 'confirmation' => null])->save();
        $this->record($set, $person, array_values($set->entries()->where('result', ReviewEntryResultEnum::Applied)->get()->all()));
        $this->forgetChanges($set);
    }

    /**
     * Every credential the entries need, before the organisation, in the global order (CredentialLockService).
     *
     * @param  list<string>|null  $proposalIds  Null locks all proposers in the set.
     * @return array<string, ApiKey> The keys whose owners are all active.
     */
    private function lockCredentials(ReviewDecisionSet $set, User $person, ?array $proposalIds): array
    {
        $proposalIds ??= $set->entries()->whereNotNull('proposal_id')->pluck('proposal_id')->all();
        $keyIds = $proposalIds === [] ? collect() : Proposal::query()->useWritePdo()
            ->where(static fn (Builder $documents) => $documents->whereKey($proposalIds)->orWhereIn('batch_id', $proposalIds))
            ->whereNotNull('api_key_id')->distinct()->pluck('api_key_id');
        $keyIds = $keyIds->push($set->api_key_id)->filter()->unique()->values()->all();
        // Also the grants that took over from them, which vouch for their proposals now.
        $keyIds = array_values(array_unique([...$keyIds, ...ApiKey::query()->useWritePdo()->whereKey($keyIds)->whereNotNull('replaced_by_api_key_id')->pluck('replaced_by_api_key_id')->all()]));
        $owners = ApiKey::query()->useWritePdo()->whereKey($keyIds)->pluck('owner_principal_id')->unique()->all();
        $chains = array_map($this->locks->ownerChain(...), array_values($owners));
        $own = $person->principals()->useWritePdo()->where('type', Principal::HUMAN_TYPE)->where('organisation_id', $set->organisation_id)->pluck('id')->all();
        $locked = $this->locks->lock(array_values(array_unique(array_merge($own, ...$chains))), $keyIds);

        return $locked['keys']->filter(fn (ApiKey $key): bool => $this->locks->isChainActive($key->owner_principal_id, $locked['principals']))->all();
    }

    /** The preparing key and its creator as they are now, judged on the locked rows. */
    private function actor(ReviewDecisionSet $set, ApiKey $key, User $person): McpReviewActorData
    {
        try {
            $perimeter = $this->scopes->fromApiKey($key->loadMissing('principal'));
        } catch (InvalidArgumentException) {
            throw $this->inactiveKey();
        }

        $actor = $set->purpose === ReviewDecisionPurposeEnum::Admin
            ? $this->adminAccess->actor($key, $perimeter, ApiKeyScopeEnum::AdminWrite)
            : $this->access->actor($key, $perimeter, ApiKeyScopeEnum::BrainReviewWrite);
        if ($actor->person->id !== $person->id || $perimeter->scopeType !== $set->scope_type || $perimeter->scopeId !== $set->scope_id) {
            throw $this->inactiveKey();
        }

        return $actor;
    }

    /** The person as they are now, in the scope where they selected the entries. */
    private function browserPerimeter(ReviewDecisionSet $set, User $person): PerimeterData
    {
        $perimeter = $this->credentials->perimeterOf($person, $set->organisation_id, $set->scope_type, $set->scope_id);

        return $perimeter !== null && ReviewDecisionSetService::canDecideIn($set, $perimeter)
            ? $perimeter
            : throw new ContractException(ContractErrorCodeEnum::Forbidden, 'You can no longer decide proposals in this scope.');
    }

    private function inactiveKey(): ContractException
    {
        return new ContractException(ContractErrorCodeEnum::Forbidden, 'The key that prepared these decisions is no longer active.');
    }

    /**
     * Whether anything differs from what was prepared. One changed entry stops the whole set, also
     * when it is not ticked. Records the reason on each entry.
     *
     * @param  list<array{entry: ReviewDecisionEntry, block: ReviewBlockEnum|null}>  $live
     * @param  list<array{entry: ReviewDecisionEntry, block: ReviewBlockEnum|null}>  $ticked
     */
    private function isStale(ReviewDecisionSet $set, ?McpReviewActorData $actor, array $live, array $ticked): bool
    {
        $isStale = count($live) !== $set->entries_count;
        $tickedIds = array_fill_keys(array_map(static fn (array $candidate): string => $candidate['entry']->id, $ticked), true);
        $reasons = $this->blockedReasons($actor, $live);
        foreach ($live as ['entry' => $entry]) {
            $reason = $reasons[$entry->id];
            // Without its proposer's access an entry is refused on its own and the others go through.
            if ($entry->gap_report_id === null && $reason !== null && ! $reason->isProposerGone() && (isset($tickedIds[$entry->id]) || $reason === ReviewBlockEnum::Changed)) {
                $entry->forceFill(['reason' => $reason->value])->save();
                $isStale = true;
            }
        }

        return $isStale;
    }

    /**
     * @param  list<array{entry: ReviewDecisionEntry, block: ReviewBlockEnum|null}>  $live
     * @return array<string, ReviewBlockEnum|null>
     */
    private function blockedReasons(?McpReviewActorData $actor, array $live): array
    {
        $proposalIds = array_values(array_filter(array_map(static fn (array $candidate): ?string => $candidate['entry']->proposal_id, $live)));
        $gapIds = array_values(array_filter(array_map(static fn (array $candidate): ?string => $candidate['entry']->gap_report_id, $live)));
        $versioned = array_filter(array_column($live, 'entry'), static fn (ReviewDecisionEntry $entry): bool => $entry->lesson_review_version !== null);
        // Without a key, what the person can read is already in the live entries.
        [$readable, $versions] = $actor === null ? [[...$proposalIds, ...$gapIds], []] : $this->actors->forConsoleCredential(
            $actor->key,
            function () use ($actor, $proposalIds, $gapIds, $versioned): array {
                $reviews = app(McpProposalReviewService::class);
                $lessonIds = array_values(array_filter(array_map(static fn (ReviewDecisionEntry $entry): ?string => $entry->proposal_id, $versioned)));

                return [[
                    ...$this->access->visibleEntryIds($actor, $proposalIds),
                    ...$this->gaps->visibleIds($actor, $gapIds),
                ], array_map($reviews->reviewVersion(...), $reviews->lessons($actor, $lessonIds))];
            },
            $this->publishing->binding($actor->key),
        );

        $reasons = [];
        foreach ($live as ['entry' => $entry, 'block' => $block]) {
            // Everything an admin change depends on is in its digest.
            $isReadable = $entry->kind !== null || in_array($entry->proposal_id ?? $entry->gap_report_id, $readable, true);
            $isCurrent = $entry->lesson_review_version === null || ($versions[$entry->proposal_id ?? ''] ?? null) === $entry->lesson_review_version;
            $reasons[$entry->id] = $isReadable && $isCurrent ? $block : ReviewBlockEnum::Changed;
        }

        return $reasons;
    }

    /**
     * Applies one entry on its own savepoint. Only a refusal is a result: any other failure, such
     * as a lost connection or a deadlock, rolls back the current transaction for retry.
     *
     * @param  LessonDraft|null  $lesson
     * @return array{result: ReviewEntryResultEnum, reason: string|null}
     */
    private function apply(PerimeterData $perimeter, User $person, ReviewDecisionEntry $entry, ?string $preparedBy, ?array $lesson = null, ?LessonDecisionAnswerData $answer = null, ?ReviewDecisionSet $set = null, ?McpReviewActorData $actor = null): array
    {
        try {
            DB::transaction(fn () => match (true) {
                $entry->kind !== null => $this->applyChange->execute($entry, $person, $preparedBy),
                $entry->gap_report_id === null && $set !== null => $this->decide($perimeter, $set, $entry, $person, $lesson, $answer),
                $actor !== null => $this->actors->forConsoleCredential(
                    $actor->key,
                    fn () => $this->decideGap->execute($entry, $person, $actor),
                    $this->publishing->binding($actor->key),
                ),
                default => $this->decideGap->execute($entry, $person, null),
            });
        } catch (ProposerRefusedException $exception) {
            return ['result' => ReviewEntryResultEnum::Failed, 'reason' => $exception->block->value];
        } catch (InvalidArgumentException $exception) {
            return ['result' => ReviewEntryResultEnum::Failed, 'reason' => ContractException::codeOf($exception)->value];
        }

        return ['result' => ReviewEntryResultEnum::Applied, 'reason' => null];
    }

    /** @param LessonDraft|null $lesson As the person saw it, so a lesson changed by an earlier entry is refused. */
    private function decide(PerimeterData $perimeter, ReviewDecisionSet $set, ReviewDecisionEntry $entry, User $person, ?array $lesson, ?LessonDecisionAnswerData $answer): void
    {
        $isApproval = $entry->decision === ReviewDecisionEnum::Approve;
        $proposal = Proposal::query()->useWritePdo()->findOrFail($entry->proposal_id);
        // The decision itself refuses a proposal outside the perimeter it gets.
        $this->decideProposal->executeConfirmedReview($set, $entry, $this->lessonScope->perimeterOf($perimeter, $proposal) ?? $perimeter, $proposal, new UpdateProposalStatusData(
            status: $isApproval ? ProposalStatusEnum::Accepted : ProposalStatusEnum::Rejected,
            // The reason a lesson was approved is the person's own. An agent's note never stands for it.
            note: $isApproval && $lesson !== null ? $answer?->note : $entry->note,
            lessonReviewHash: $isApproval ? $lesson['review_hash'] ?? null : null,
            isLessonRemovingCheck: $isApproval ? $answer?->isRemovingCheck : null,
        ), $person);
    }

    /** The confirmed action keeps what it needs. Discard its draft details from the set. */
    private function forgetChanges(ReviewDecisionSet $set): void
    {
        $set->entries()->whereNotNull('payload')->reorder()->update(['payload' => null]);
    }

    /**
     * The decision belongs to the person. The entry links the key that prepared it.
     *
     * @param  list<ReviewDecisionEntry>  $applied
     */
    private function record(ReviewDecisionSet $set, ?User $person, array $applied): void
    {
        $isAdmin = $set->purpose === ReviewDecisionPurposeEnum::Admin;
        $event = $isAdmin ? 'admin.changes_confirmed' : 'review.decisions_completed';
        $this->activity->logDurably('brain', $event, $event, $person, [
            ...$this->auditContext($set),
            'applied_count' => count($applied),
            ...($isAdmin ? [
                'kind' => $set->entries()->value('kind'),
                'user_ids' => array_values(array_filter(array_map(static fn (ReviewDecisionEntry $entry): ?string => $entry->payload['user_id'] ?? null, $applied))),
                'role_ids' => array_values(array_filter(array_map(static fn (ReviewDecisionEntry $entry): ?int => $entry->payload['role_id'] ?? null, $applied))),
            ] : [
                'failed_count' => $set->entries()->where('result', ReviewEntryResultEnum::Failed)->count(),
                'unticked_count' => $set->entries()->where('result', ReviewEntryResultEnum::Unticked)->count(),
            ]),
            'proposal_ids' => array_values(array_filter(array_map(static fn (ReviewDecisionEntry $entry): ?string => $entry->proposal_id, $applied))),
            'gap_ids' => array_values(array_filter(array_map(static fn (ReviewDecisionEntry $entry): ?string => $entry->gap_report_id, $applied))),
        ]);
    }

    /** @return array<string, bool|string|null> */
    private function auditContext(ReviewDecisionSet $set): array
    {
        return [
            'organisation_id' => $set->organisation_id,
            'scope_type' => $set->scope_type->value,
            'scope_id' => $set->scope_id,
            'decision_set_id' => $set->id,
            // This key prepared the list. Only the authenticated person can confirm it.
            'prepared_by' => $set->api_key_id,
            ...($set->is_prepared_in_browser ? ['is_prepared_in_browser' => true] : []),
            'outcome' => $set->state->value,
        ];
    }
}
