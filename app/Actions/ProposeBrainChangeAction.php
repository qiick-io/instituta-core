<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Support\ManagedRuleBlocksService;
use App\Data\AgentLessonData;
use App\Data\AgentLessonSignalData;
use App\Data\IdempotencyKeyData;
use App\Data\ProposeBrainChangeData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Exceptions\NativeAuthorityRefusedException;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Notifications\ProposalOpenedNotification;
use App\Services\ActivityEventLoggerService;
use App\Services\AgentLessonDraftIntakeService;
use App\Services\AgentLessonDraftRateService;
use App\Services\AgentLessonEvidenceService;
use App\Services\AgentLessonService;
use App\Services\AgentLessonTaskRecordService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\BrainRequestScopeService;
use App\Services\ContractAuditService;
use App\Services\FrontmatterEditorService;
use App\Services\IdempotencyKeyService;
use App\Services\NativeProposalIntakeService;
use App\Services\NativePublishingPolicyService;
use App\Services\NotifyOrganisationUsersService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\ProposalContentScreeningService;
use App\Services\ProposalDestinationService;
use App\Services\StepUp\InstitutaStepUpService;
use App\Services\VaultSnapshotService;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Qiick\Access\AccessAuthorityLockService;

/**
 * Opens a scoped brain write proposal (never mutates the durable git store).
 *
 * Updates and deletes name the version their author read (#198): the item's `content_hash`,
 * or for a one-section edit that section's hash. A stale base is refused here, so the author
 * re-reads before proposing; materialising checks the file again before writing.
 *
 * @side-effect Persists a Proposal, audits the attempt, logs proposal.opened (no body).
 */
final class ProposeBrainChangeAction
{
    /** A draft made from a gap: it never publishes directly and never replays an ordinary proposal. */
    public const string GAP_DRAFT_SURFACE = 'mcp-gap-draft';

    public const string GAP_DRAFT_REQUIRES_REVIEW = 'gap_draft_requires_review';

    /** Matching drafts authorised by one query while the publication lock is held. */
    public const int REPLAY_CHUNK = 25;

    public function __construct(
        private readonly ContractAuditService $audit = new ContractAuditService,
        private readonly ActivityEventLoggerService $activity = new ActivityEventLoggerService,
        private readonly PerimeterScopeColumnsService $scopeColumns = new PerimeterScopeColumnsService,
        private readonly FrontmatterEditorService $frontmatter = new FrontmatterEditorService,
        private readonly ProposalContentScreeningService $screening = new ProposalContentScreeningService,
    ) {}

    /**
     * @template TResult
     *
     * @param  ApiKey|null  $apiKey  Null when a signed-in person proposes from the web UI.
     * @param  User|null  $actor  The signed-in person on the web; for keys the key's user.
     * @param  bool  $shouldDeferNativePublication  A native batch already holds the mutex and owns publication, notifications and refusal auditing.
     * @param  (Closure(Proposal): TResult)|null  $prepareResult  Reads necessary for the caller's result must succeed before commit.
     * @return ($prepareResult is null ? Proposal : TResult)
     */
    public function execute(
        PerimeterData $perimeter,
        ?ApiKey $apiKey,
        #[\SensitiveParameter] ProposeBrainChangeData $payload,
        string $surface,
        ?User $actor = null,
        ?IdempotencyKeyData $idempotency = null,
        bool $shouldDeferNativePublication = false,
        ?Closure $prepareResult = null,
        #[\SensitiveParameter] ?AgentLessonData $lesson = null,
        ?AgentLessonSignalData $signal = null,
    ): mixed {
        if ($perimeter->role === RoleEnum::Guest) {
            throw new ContractException(ContractErrorCodeEnum::GuestRefused, 'Guests cannot propose changes.');
        }

        [$organisationId, $companyId, $productId] = $this->scopeColumns->columnsFor($perimeter);

        if ($organisationId === null || $organisationId === '') {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'Proposal requires a resolvable organisation scope.');
        }

        $lessons = app(AgentLessonService::class);
        if ($lesson !== null && ($surface !== 'mcp' || $apiKey === null || $shouldDeferNativePublication
            || $payload->action !== ProposalActionEnum::Create || $payload->target !== 'native'
            || $payload->path !== AgentLessonService::path($payload->stableKey)
            || $payload->body !== AgentLessonService::SHELL || $payload->title !== AgentLessonService::TITLE
            || $payload->sourceId !== null || $payload->nativeMetadata() !== null)) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Lessons require typed native submission.');
        }

        $this->screening->assertSafe([
            $payload->stableKey, $payload->title, $payload->path, $payload->area, $payload->body, $payload->sectionAnchor, $payload->summary,
        ], $payload->frontmatterChanges);

        // Draft intake can check evidence before the publication mutex. Review checks it again under the write lock.
        $hasReadableEvidence = $lesson === null
            || app(AgentLessonEvidenceService::class)->readable($lesson->evidence, $organisationId, $perimeter) !== null;

        $connection = DB::connection();
        AccessAuthorityLockService::assertCommittedIsolation($connection);
        $store = function () use ($connection, $perimeter, $payload, $organisationId, $companyId, $productId, $apiKey, $surface, $actor, $idempotency, $shouldDeferNativePublication, $lesson, $lessons, $hasReadableEvidence, $signal): Proposal {
            // shortcut: the global lock serializes publications until laravel-access supports a scoped organisation fence.
            if (! $shouldDeferNativePublication) {
                AccessAuthorityLockService::acquire($connection);
            }
            $binding = app(IdempotencyKeyService::class)->bindable($apiKey, $idempotency);
            $publishing = app(NativePublishingPolicyService::class);
            // A keyed replay binding already holds the principal and API key locks.
            $lockedKey = $binding === null ? $publishing->lockCredential($apiKey) : $apiKey?->fresh();
            if ($apiKey !== null && ($lockedKey === null || $lockedKey->ceiling_version !== $apiKey->ceiling_version)) {
                throw new ContractException(ContractErrorCodeEnum::Forbidden, 'The proposal cannot be published with the current access.');
            }
            Organisation::query()->lockForUpdate()->findOrFail($organisationId);
            $isCreate = $payload->action === ProposalActionEnum::Create;
            $isRestore = $payload->action === ProposalActionEnum::Restore;
            $item = $isCreate || $isRestore ? null : $this->resolveItem($perimeter, $payload);
            $source = match (true) {
                $isRestore => Source::query()->where('organisation_id', $organisationId)->where('provider', SourceProviderEnum::Native)
                    ->lockForUpdate()->find($payload->sourceId),
                $item !== null => Source::query()->where('organisation_id', $organisationId)->lockForUpdate()->find($item->source_id),
                default => app(ProposalDestinationService::class)->forCreate($perimeter, $payload, $organisationId, $companyId, $productId),
            };
            if ($source === null) {
                throw new ContractException(ContractErrorCodeEnum::NotFound, 'The proposal source is unavailable. Re-read the item before proposing.');
            }

            $taskItemId = null;
            if ($lesson !== null) {
                $lessons->assertCaptureScope($perimeter, $source, $lesson);
                $intake = app(AgentLessonDraftIntakeService::class);
                if ($signal !== null) {
                    $intake->assertEnabled($source, $lesson, $signal);
                }
                $replay = $binding === null ? null
                    : $this->replayLesson($perimeter, $lockedKey, $binding, $source, $publishing, $lessons);
                if ($replay !== null) {
                    return $replay;
                }
                $lesson->assertLiveExpiry();
                app(AgentLessonDraftRateService::class)->debit($organisationId, $lockedKey);
                $lessons->screen($lesson);
                if (! $hasReadableEvidence) {
                    throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A pinned record is missing, outdated or not readable with this connection. '.AgentLessonData::EVIDENCE_HELP);
                }
                if ($signal !== null) {
                    if ($signal->session !== null) {
                        // The session belongs to the scope of the credential, which can be broader than the product.
                        app(VaultSnapshotService::class)->select(app(BrainRequestScopeService::class)->fromApiKey($lockedKey), $lockedKey, $signal->session, null);
                    }
                    $taskItemId = $intake->taskItemId($perimeter, $signal->taskReference, isProposing: true);
                    $duplicate = $intake->countDuplicate($perimeter, $lockedKey, $source, $lesson, $taskItemId, $signal, $binding);
                    if ($duplicate !== null) {
                        $this->audit->record('instituta_propose', $perimeter, $apiKey, [$duplicate->id]);

                        return $duplicate;
                    }
                }
                $intake->assertCapacity($perimeter, $lockedKey, $source);
            }

            $isNative = $source->getRawOriginal('provider') === SourceProviderEnum::Native->value;
            $path = $payload->pathFor($isNative);
            if ($isNative && $payload->action !== ProposalActionEnum::Delete && AgentLessonTaskRecordService::isTaskRecordPath($item->path ?? $path)) {
                // Task records can be recalled with lessons, so screen their plain-text fields before routing.
                $this->screening->assertTaskRecord([$payload->title, $path, (string) $payload->area, (string) $payload->body], $lockedKey !== null);
            }
            if ($isNative && $lesson === null && AgentLessonService::isReservedPath($path)
                && ($payload->action !== ProposalActionEnum::Delete || $surface !== 'web' || $apiKey !== null
                    || $payload->body !== null || $item === null || $item->path !== $path
                    || ($payload->area !== null && $payload->area !== $item->area)
                    || ! app(InstitutaStepUpService::class)->allowsBrowserSession(request())
                    || $lessons->forRevision($item->organisation_id, $source->id, $item->stable_key, $payload->baseRevisionId) === null)) {
                throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The native agent lessons path is reserved for typed submission and human removal.');
            }
            if ($path !== $payload->path) {
                $this->screening->assertSafe([$path]);
            }

            if ($payload->ingestMetadata !== null && (! $isNative || ($item !== null && $item->trust_level !== TrustLevelEnum::Untrusted))) {
                // A replacement would keep the item's trust, so uploaded text could otherwise become governing.
                throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'An uploaded file can only replace an Evidence only native document.');
            }
            if ($payload->nativeMetadata() !== null && (! $isNative || ! $isCreate)) {
                throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Type, trust, severity and summary are allowed on native creates only.');
            }
            if ($payload->summary !== null && (! in_array($payload->type, ['rule', 'decision'], true) || trim($payload->summary) === ''
                || mb_strlen($payload->summary) > ProposeBrainChangeData::MAX_SUMMARY_CHARACTERS)) {
                throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A summary needs a new rule or decision and at most '.ProposeBrainChangeData::MAX_SUMMARY_CHARACTERS.' characters of text.');
            }

            if (! $isNative) {
                $this->assertFrontmatterChanges($payload);
                if ($isCreate) {
                    $this->assertSameManagedMarkers('', $payload->body ?? '');
                }
            }

            if ($item === null) {
                $this->assertCreateBase($perimeter, $payload, $source);
            }
            $base = $item === null ? null : $this->resolveBase($payload, $item, $isNative);
            $this->assertHasContent($payload);

            $hasHiddenOccupant = false;
            if ($isNative && ! $isRestore) {
                $existing = app(NativeProposalIntakeService::class)->validate($payload, $source, $item);
                // A queued draft for a path that a hidden item holds is stored, and replayed, like any
                // other: only the reviewer learns of the conflict.
                $hasHiddenOccupant = $existing !== null && ! app(BrainPerimeterQueryService::class)->restrict(Item::query(), $perimeter, recordIds: [$existing->id])->exists();
                if ($isCreate && $surface === 'mcp' && ! $shouldDeferNativePublication && $lockedKey !== null) {
                    $replay = $this->replayNativeCreate($perimeter, $lockedKey, $payload, $source, $hasHiddenOccupant ? null : $existing, $publishing);
                    if ($replay !== null) {
                        return $replay;
                    }
                }
                if ($existing !== null && ! $hasHiddenOccupant) {
                    throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The proposal conflicts with the current destination.');
                }
                $this->assertNativeArea($perimeter, $payload, $item);
            }
            if ($isRestore && ($payload->baseRevisionId === null || $payload->restoreRevisionId === null
                || $payload->body !== null || $payload->frontmatterChanges !== null)) {
                throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Restore needs a current and an earlier revision ID.');
            }

            $proposal = Proposal::query()->create([
                'organisation_id' => $organisationId,
                'company_id' => $companyId,
                'product_id' => $productId,
                'scope_type' => $perimeter->scopeType,
                'scope_id' => $perimeter->scopeId,
                'source_id' => $source->id,
                'status' => ProposalStatusEnum::Open,
                'action' => $payload->action,
                'stable_key' => $isNative && $isCreate && $lesson === null ? Str::uuid7()->toString() : $payload->stableKey,
                'title' => $payload->title,
                'path' => $path,
                'area' => $payload->areaFor($isNative),
                'proposed_by_principal_id' => $perimeter->principalId,
                'api_key_id' => $apiKey?->id,
                'client_kind' => $apiKey === null ? 'web' : ($apiKey->oauth_client_id === null ? 'api_key' : 'oauth'),
                'oauth_client_id' => $apiKey?->oauth_client_id,
                'body' => $payload->body,
                'frontmatter_changes' => $isNative ? $payload->nativeMetadata() : $payload->frontmatterChanges,
                'ingest_metadata' => $payload->ingestMetadata,
                'base_revision_id' => $isNative && ! $isCreate ? $payload->baseRevisionId : null,
                'restore_revision_id' => $payload->restoreRevisionId,
                'base_content_hash' => $base['base_content_hash'] ?? null,
                'base_commit' => $base['base_commit'] ?? null,
                'section_anchor' => $payload->sectionAnchor,
                'base_section_hash' => $base['base_section_hash'] ?? null,
                'idempotency_key' => $binding?->key,
                'idempotency_fingerprint' => $binding?->fingerprint,
                'lesson_case_result' => $lesson === null ? null : ($taskItemId === null ? 'unattributed' : 'added'),
                'replay_hash' => $isNative && $isCreate && $lesson === null && $apiKey !== null ? $payload->replayHash() : null,
            ]);

            if ($lesson !== null) {
                (new AgentLesson)->forceFill([
                    ...$lesson->fields(),
                    'id' => $proposal->stable_key,
                    'organisation_id' => $organisationId,
                    'product_id' => $productId,
                    'source_id' => $source->id,
                    'proposal_id' => $proposal->id,
                    'draft_signal' => $signal?->signal,
                    'content_signature' => AgentLessonDraftIntakeService::contentSignature($lesson),
                ])->save();
                if ($taskItemId !== null) {
                    app(AgentLessonDraftIntakeService::class)->recordDraft($proposal->id, $proposal->stable_key, $taskItemId, $lockedKey, $signal, $lesson->evidence);
                }
            }

            // One commit with the proposal and its Idempotency-Key, so a failure leaves nothing a retry could duplicate (#379).
            $this->recordOpened($proposal, $perimeter, $apiKey, $payload, $surface, $actor, $organisationId);

            if ($surface === self::GAP_DRAFT_SURFACE) {
                $proposal->forceFill(['native_routing_reason' => self::GAP_DRAFT_REQUIRES_REVIEW])->save();
            }

            if ($isNative) {
                $current = $publishing->currentItem($proposal, $source, isOccupantIgnored: $hasHiddenOccupant);
                if ($isRestore) {
                    $restored = $publishing->restoreTarget($proposal, $source, $current);
                    $proposal->forceFill(['area' => $restored['target']->getRawOriginal('area')])->save();
                }
                $author = $publishing->author($proposal, $source, $current, $lockedKey);
                $reason = $surface === self::GAP_DRAFT_SURFACE ? self::GAP_DRAFT_REQUIRES_REVIEW
                    : $publishing->routingReason($proposal, $source, $current, $lockedKey, $author['person'], $author['perimeter']);
                $proposal->forceFill(['native_routing_reason' => $reason])->save();
                if ($hasHiddenOccupant && $publishing->isDirectReason($reason)) {
                    // Paths are unique, so an immediate publication cannot succeed or be postponed unnoticed.
                    throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The proposal conflicts with the current destination.');
                }
                if (! $shouldDeferNativePublication && $publishing->isDirectReason($reason)) {
                    app(PublishNativeProposalAction::class)->execute($proposal, $source, $current, directActor: $lockedKey ?? $author['person']);
                }
            }

            return $proposal;
        };

        try {
            [$proposal, $result] = $connection->transaction(function () use ($store, $prepareResult): array {
                $proposal = $store();

                return [$proposal, $prepareResult === null ? $proposal : $prepareResult($proposal)];
            }, attempts: 3);
        } catch (NativeAuthorityRefusedException $exception) {
            if (! $shouldDeferNativePublication) {
                $this->activity->proposalAuthorityRefused($organisationId, $perimeter->principalId, $apiKey, $actor);
            }

            throw $exception;
        }

        // After commit and failure-isolated: a lost notice must not turn a stored proposal into an error.
        if (! $shouldDeferNativePublication && $proposal->wasRecentlyCreated && $proposal->status === ProposalStatusEnum::Open) {
            rescue(fn () => app(NotifyOrganisationUsersService::class)->notifyAboutProposal(
                $proposal,
                new ProposalOpenedNotification($proposal),
            ));
        }

        return $result;
    }

    private function replayLesson(PerimeterData $perimeter, ApiKey $key, IdempotencyKeyData $binding, Source $source, NativePublishingPolicyService $publishing, AgentLessonService $lessons): ?Proposal
    {
        $proposal = Proposal::query()->useWritePdo()->where('api_key_id', $key->id)
            ->where('idempotency_key', $binding->key)->first() ?? app(AgentLessonDraftIntakeService::class)->boundDuplicate($perimeter, $key, $binding);
        if ($proposal === null) {
            return null;
        }

        if (! hash_equals((string) $proposal->idempotency_fingerprint, $binding->fingerprint)
            || $proposal->source_id !== $source->id || $proposal->path !== AgentLessonService::path($proposal->stable_key)
            || ($proposal->status === ProposalStatusEnum::Open && $lessons->forProposal($proposal) === null)) {
            throw new ContractException(ContractErrorCodeEnum::IdempotencyPayloadMismatch, 'This Idempotency-Key was used for a different request.');
        }

        $current = $proposal->materialisation_status === ProposalMaterialisationStatusEnum::Applied
            ? $publishing->currentItem($proposal, $source, isReplayingCreate: true)
            : null;
        $publishing->author($proposal, $source, $current, $key);
        $this->audit->record('instituta_propose', $perimeter, $key, [$proposal->id]);

        // A counted report carries the caller's attribution for the check above. Return the stored draft.
        $canonical = app(AgentLessonDraftIntakeService::class)->canonical($perimeter, $proposal);
        if ($canonical->status === ProposalStatusEnum::Open) {
            $draft = $lessons->forProposal($canonical);
            if ($draft === null || ! $lessons->isReadable($perimeter, $draft) || ! $lessons->hasReadableEvidence($draft, $perimeter)) {
                throw new ContractException(ContractErrorCodeEnum::NotFound, 'The proposal is no longer available.');
            }
        }

        return $canonical->forceFill(['lesson_case_result' => $proposal->lesson_case_result]);
    }

    /** Recheck a same-credential draft or the live create revision under the destination lock. */
    private function replayNativeCreate(
        PerimeterData $perimeter,
        ApiKey $key,
        #[\SensitiveParameter] ProposeBrainChangeData $payload,
        Source $source,
        ?Item $item,
        NativePublishingPolicyService $publishing,
    ): ?Proposal {
        $candidates = Proposal::query()->useWritePdo()
            ->where('api_key_id', $key->id)->where('proposed_by_principal_id', $perimeter->principalId)
            ->where('source_id', $source->id)->where('action', ProposalActionEnum::Create)->whereNull('batch_id');

        if ($item === null) {
            // The hash finds the same content by index, so no draft is loaded to compare it under the lock.
            $candidates->where('replay_hash', $payload->replayHash())->where('status', ProposalStatusEnum::Open);
            $proposal = null;
            // Every match is authorised before one is chosen, so a hidden one never stands in for a readable one.
            foreach ($candidates->select('id')->lazyById(self::REPLAY_CHUNK)->chunk(self::REPLAY_CHUNK) as $matches) {
                $ids = array_values($matches->map(static fn (Proposal $match): string => $match->id)->all());
                $proposal = Proposal::query()->useWritePdo()->visibleIn($perimeter, $ids)->orderBy('proposals.id')->first();
                if ($proposal !== null) {
                    break;
                }
            }
        } else {
            // Publication clears the draft body. Compare the canonical Markdown from the live create revision.
            $revision = app(BrainPerimeterQueryService::class)->restrict(ItemRevision::query(), $perimeter)
                ->where('organisation_id', $source->organisation_id)->where('source_id', $source->id)
                ->where('item_id', $item->id)->where('revision_generation', $item->getRawOriginal('revision_generation'))
                ->where('binding_generation', 0)->where('native_action', ProposalActionEnum::Create)->whereNull('withdrawn_at')->first();
            if ($revision === null || $revision->getRawOriginal('native_markdown') !== str_replace(["\r\n", "\r"], "\n", $payload->body ?? '')) {
                return null;
            }

            $published = $candidates->whereKey($revision->getRawOriginal('proposal_id'))->where('item_revision_id', $revision->id)
                ->where('materialisation_status', ProposalMaterialisationStatusEnum::Applied)->first();
            $isSame = $published !== null && $published->title === $payload->title && $published->path === $payload->pathFor(true)
                && $published->area === $payload->areaFor(true) && $published->frontmatter_changes == $payload->nativeMetadata();
            $proposal = $isSame ? Proposal::query()->useWritePdo()->visibleIn($perimeter, [$published->id])->first() : null;
        }
        if ($proposal === null) {
            return null;
        }

        $current = $publishing->currentItem($proposal, $source, isReplayingCreate: $item !== null, isOccupantIgnored: $item === null);
        $publishing->author($proposal, $source, $current, $key);
        $this->audit->record('instituta_propose', $perimeter, $key, [$proposal->id]);

        return $proposal;
    }

    /**
     * A replayed update or delete (#379) shows its proposal only while the item it changes is still
     * in the perimeter: once that item is gone, the replay gets the refusal a new proposal would.
     * The item is found only in its own recorded source: once that source is removed (source_id
     * nulled), an item with the same stable_key elsewhere is a different item.
     *
     * @throws ContractException When the backing item is no longer in the perimeter.
     */
    public function assertBackingItem(PerimeterData $perimeter, Proposal $proposal): void
    {
        if ($proposal->action === ProposalActionEnum::Restore
            || ($proposal->action === ProposalActionEnum::Delete && $proposal->materialisation_status === ProposalMaterialisationStatusEnum::Applied)) {
            $revisionId = $proposal->item_revision_id ?? $proposal->base_revision_id;
            if ($revisionId === null || ! app(BrainPerimeterQueryService::class)->restrict(ItemRevision::query(), $perimeter)
                ->where('organisation_id', $proposal->organisation_id)->where('source_id', $proposal->source_id)->whereKey($revisionId)->exists()) {
                throw new ContractException(ContractErrorCodeEnum::NotFound, 'The proposal revision is no longer available.');
            }

            return;
        }

        if ($proposal->action === ProposalActionEnum::Create) {
            return;
        }

        $isPresent = $proposal->source_id !== null
            && app(BrainPerimeterQueryService::class)->restrict(Item::query(), $perimeter, BrainResourceRegistryService::WRITE)
                ->where('source_id', $proposal->source_id)
                ->where('stable_key', $proposal->stable_key)
                ->exists();

        if (! $isPresent) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'No item with this stable_key in your perimeter; re-read the brain.');
        }
    }

    private function recordOpened(
        Proposal $proposal,
        PerimeterData $perimeter,
        ?ApiKey $apiKey,
        ProposeBrainChangeData $payload,
        string $surface,
        ?User $actor,
        string $organisationId,
    ): void {
        $this->audit->record(
            toolOrEndpoint: match ($surface) {
                'mcp' => 'instituta_propose',
                self::GAP_DRAFT_SURFACE => ResolveGapAction::TOOL,
                'web' => 'POST /review/proposals',
                default => 'POST /proposals',
            },
            perimeter: $perimeter,
            apiKey: $apiKey,
            itemIds: [$proposal->id],
        );

        $apiKey?->loadMissing('principal.user');
        $this->activity->proposalOpened($proposal, $actor ?? $apiKey?->principal?->user, [
            'organisation_id' => $organisationId,
            'proposal_id' => $proposal->id,
            'api_key_id' => $apiKey?->id,
            'action' => $payload->action->value,
            'stable_key' => $proposal->stable_key,
            'source_id' => $proposal->source_id,
            'status' => ProposalStatusEnum::Open->value,
        ]);
    }

    /**
     * Frontmatter changes (#219) are allowed on update only, with values that fit the format.
     *
     * @throws InvalidArgumentException When they are not.
     */
    private function assertFrontmatterChanges(ProposeBrainChangeData $payload): void
    {
        if ($payload->frontmatterChanges === null) {
            return;
        }

        if ($payload->action !== ProposalActionEnum::Update) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'frontmatter is only allowed on update.');
        }

        $this->frontmatter->assertValid($payload->frontmatterChanges);
    }

    /**
     * An update carries a body (whole file or one section), frontmatter changes, or both.
     *
     * @throws InvalidArgumentException When it carries nothing to change.
     */
    private function assertHasContent(ProposeBrainChangeData $payload): void
    {
        $hasBody = $payload->body !== null && $payload->body !== '';

        if ($payload->sectionAnchor !== null && ! $hasBody) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A section edit needs the section\'s new markdown as body.');
        }

        if ($payload->action === ProposalActionEnum::Update && ! $hasBody && $payload->frontmatterChanges === null) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'An update needs a body, frontmatter changes, or both.');
        }
    }

    /** A native edit must be writable in both the current and proposed area. */
    private function assertNativeArea(PerimeterData $perimeter, ProposeBrainChangeData $payload, ?Item $item): void
    {
        if ($item !== null && $payload->area !== null && $payload->area !== $item->area
            && ! app(BrainPerimeterQueryService::class)->allowsLocation(
                $perimeter, BrainResourceRegistryService::WRITE, $payload->area, $item->path, $item->visibility, $item->source_id,
            )) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'The proposed area is outside your perimeter.');
        }
    }

    private function assertCreateBase(PerimeterData $perimeter, ProposeBrainChangeData $payload, Source $destination): void
    {
        if ($payload->sectionAnchor !== null) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'section_anchor is only allowed on update.');
        }

        if ($destination->provider === SourceProviderEnum::Native) {
            return;
        }

        if ($payload->stableKey === '') {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Pass stable_key for a repository proposal.');
        }

        $queries = app(BrainPerimeterQueryService::class);
        if ($queries->restrict(Item::query(), $perimeter, BrainResourceRegistryService::WRITE)
            ->where('source_id', $destination->id)->where('stable_key', $payload->stableKey)->exists()) {
            throw new ContractException(ContractErrorCodeEnum::ItemExists, 'An item with this stable_key already exists; propose an update instead.');
        }
    }

    /** A key shared by visible sources needs the source UUID from the item's citation. */
    private function resolveItem(PerimeterData $perimeter, ProposeBrainChangeData $payload): Item
    {
        $items = app(BrainPerimeterQueryService::class)->restrict(Item::query(), $perimeter, BrainResourceRegistryService::WRITE)
            ->where('stable_key', $payload->stableKey)
            ->when($payload->sourceId !== null, fn ($query) => $query->where('source_id', $payload->sourceId))
            ->limit(2)->get();

        if ($items->count() > 1) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'More than one item has this stable_key. Pass source_id.');
        }

        $existingItem = $items->first();
        if (! $existingItem instanceof Item) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'No item with this stable_key in your perimeter; re-read the brain.');
        }

        return $existingItem;
    }

    /**
     * The content version the reviewer can apply only while it matches the item or section.
     *
     * @return array{base_content_hash: string, base_commit: string|null, base_section_hash: string|null}
     */
    private function resolveBase(ProposeBrainChangeData $payload, Item $existingItem, bool $isNative): array
    {
        if ($payload->path !== $existingItem->path) {
            throw new ContractException(ContractErrorCodeEnum::PathMismatch, 'path must be the item\'s current path ('.$existingItem->path.').');
        }

        $base = [
            'base_content_hash' => $existingItem->content_hash,
            'base_commit' => $existingItem->commit,
            'base_section_hash' => null,
        ];

        if ($payload->sectionAnchor === null) {
            $this->assertCurrent($payload->baseContentHash, $existingItem->content_hash, 'base_content_hash');

            return $base;
        }

        if ($payload->action === ProposalActionEnum::Delete) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'section_anchor is only allowed on update.');
        }

        /** @var ItemSection|null $section */
        $section = $existingItem->sections()->where('anchor', $payload->sectionAnchor)->first();

        if (! $section instanceof ItemSection) {
            throw new ContractException(ContractErrorCodeEnum::SectionMissing, 'No section with this anchor in the item; re-read it.');
        }

        $currentSectionHash = ItemSection::hashOf($section->markdown);

        if ($currentSectionHash === null) {
            throw new ContractException(ContractErrorCodeEnum::SectionNotSynced, 'This section has no stored markdown yet; re-sync the source before editing sections.');
        }

        if ($payload->baseSectionHash !== null) {
            $this->assertCurrent($payload->baseSectionHash, $currentSectionHash, 'base_section_hash');
        } else {
            $this->assertCurrent($payload->baseContentHash, $existingItem->content_hash, 'base_content_hash');
        }

        if (! $isNative && $payload->body !== null && $payload->body !== '') {
            $this->assertSameManagedMarkers($section->markdown ?? '', $payload->body);
        }

        return [...$base, 'base_section_hash' => $currentSectionHash];
    }

    /** Submission can compare an indexed section or a new document before reading the source file. */
    private function assertSameManagedMarkers(string $current, string $proposed): void
    {
        if (ManagedRuleBlocksService::markerLines($proposed) !== ManagedRuleBlocksService::markerLines($current)) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Update managed Instituta rule export markers through a repository pull request.');
        }
    }

    /**
     * @throws InvalidArgumentException When the author sent no base or an old one.
     */
    private function assertCurrent(?string $sentHash, string $currentHash, string $field): void
    {
        if ($sentHash === null) {
            throw new ContractException(ContractErrorCodeEnum::BaseRequired, $field.' is required: send the version you read.');
        }

        if (! hash_equals($currentHash, $sentHash)) {
            throw new ContractException(ContractErrorCodeEnum::StaleBase, 'The content changed since you read it ('.$field.' is stale); re-read and propose again.');
        }
    }
}
