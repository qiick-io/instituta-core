<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\ManageNativeSourcePolicyAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\NativePublishingModeEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Exceptions\NativeAuthorityRefusedException;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\SourcePolicyRequest;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService as Resource;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Qiick\McpOAuth\Data\GrantBindingData;

/** Evaluates native publication against the live author, creator and review perimeters. */
final readonly class NativePublishingPolicyService
{
    public const string GOVERNING_REQUIRES_REVIEW = 'governing_requires_review';

    public const string AUTHORITATIVE_REQUIRES_REVIEW = 'authoritative_requires_review';

    public const string CONTENT_REQUIRES_REVIEW = 'content_requires_review';

    public function __construct(
        private BrainPerimeterQueryService $perimeters,
        private BrainRequestScopeService $scopes,
        private BrainPerimeterActorResolverService $actors,
        private CredentialLockService $credentials,
        private BrainAreaService $areaNames,
        private ProposerKeyService $proposers,
        private ProposalTextScanService $scan,
    ) {}

    public function canDelegate(?User $creator, ScopeTypeEnum $scopeType, string $scopeId, ApiKeyScopeEnum $ability): bool
    {
        [$organisationId] = app(PerimeterScopeColumnsService::class)->forScope($scopeType, $scopeId);
        $principal = $creator?->principals()->useWritePdo()->active()->where('type', Principal::HUMAN_TYPE)
            ->where('organisation_id', $organisationId)->first();
        $perimeter = $principal === null ? null : $this->scopes->forScope($principal, $scopeType, $scopeId);
        $action = $ability === ApiKeyScopeEnum::BrainPublish ? Resource::PUBLISH : Resource::DELETE;

        return $creator !== null && $creator->is_active && $perimeter !== null && $perimeter->role !== RoleEnum::Guest
            && $this->actors->forRecipient($creator, fn (): bool => $this->perimeters->allowsUnrestrictedScope($perimeter, $action));
    }

    public function sourceForSettings(PerimeterData $perimeter): ?Source
    {
        [$organisationId, $companyId, $productId] = app(PerimeterScopeColumnsService::class)->columnsFor($perimeter);

        return $organisationId === null ? null : Source::query()->useWritePdo()->where('organisation_id', $organisationId)
            ->where('company_id', $companyId)->where('product_id', $productId)->where('provider', SourceProviderEnum::Native)
            ->where('scope_type', $perimeter->scopeType)->where('ingest_state', 'active')->where('content_state', 'visible')->first();
    }

    /** @return array{scopeId:string, canSetRule:bool, canSetOverrides:bool, mode:string, effectiveMode:string, fourEyes:bool, isEffectiveFourEyes:bool, sourceOverride:bool, areas:list<array{id:string, label:string}>, needsChoice:bool}|null */
    public function settings(PerimeterData $perimeter): ?array
    {
        if (! $perimeter->canReadPersonalData() || request()->bearerToken() !== null) {
            return null;
        }

        $canSetRule = $perimeter->role === RoleEnum::Owner && $this->perimeters->allowsUnrestrictedScope($perimeter, Resource::MANAGE);
        $canSetOverrides = $this->perimeters->allowsUnrestrictedScope($perimeter, Resource::MANAGE_REVIEW_OVERRIDES);
        $source = $canSetRule || $canSetOverrides ? $this->sourceForSettings($perimeter) : null;
        if ($source === null) {
            return null;
        }

        $scope = match ($perimeter->scopeType) {
            ScopeTypeEnum::Organisation => $source->organisation,
            ScopeTypeEnum::Company => $source->company,
            ScopeTypeEnum::Product => $source->product,
        };
        $mode = $scope?->getAttribute('native_publish_mode');
        $rule = $this->rule($source);
        $areas = array_values(array_map(strval(...), DB::table('native_review_areas')->where('organisation_id', $source->organisation_id)
            ->where('company_id', $source->company_id)->where('product_id', $source->product_id)->orderBy('area')->pluck('area')->all()));
        $areaNames = $this->areaNames->names($perimeter, $areas);

        return [
            'scopeId' => $perimeter->scopeId,
            'canSetRule' => $canSetRule,
            'canSetOverrides' => $canSetOverrides,
            'mode' => is_string($mode) ? $mode : 'inherit',
            'effectiveMode' => $rule['mode']->value,
            'fourEyes' => (bool) $scope?->getAttribute('native_four_eyes'),
            'isEffectiveFourEyes' => $rule['fourEyes'],
            'sourceOverride' => (bool) $source->getAttribute('native_always_review'),
            'areas' => array_map(fn (string $area): array => ['id' => $area, 'label' => $this->areaNames->label($area, $areaNames[$area] ?? null)], $areas),
            'needsChoice' => $canSetRule && $mode === null && $source->scope_type === ScopeTypeEnum::Organisation
                && $rule['mode'] === NativePublishingModeEnum::Publishers,
        ];
    }

    /**
     * Whether saving this rule drops a second reviewer that is in force now. The reviewer may
     * come from a parent scope, so the effective rule is read. The identity confirmation and the
     * write both ask, the write under its locks.
     */
    public function removesFourEyes(PerimeterData $perimeter, ?string $mode, bool $fourEyes): bool
    {
        $settings = $this->settings($perimeter);
        $source = $this->sourceForSettings($perimeter);

        if ($settings === null || $source === null || ! $settings['canSetRule'] || ! $this->rule($source)['fourEyes']) {
            return false;
        }

        // A scope that inherits and keeps inheriting changes nothing. Returning to the parent's rule is confirmed.
        return $mode === null
            ? $settings['mode'] !== 'inherit'
            : ! ($mode === NativePublishingModeEnum::AlwaysReview->value && $fourEyes);
    }

    /** @return list<array{id:string, kind:string, value:string|bool, sourceName:string}> */
    public function policyRequests(PerimeterData $perimeter, User $person): array
    {
        $source = $perimeter->canReadPersonalData() ? $this->sourceForSettings($perimeter) : null;
        if ($source === null || ! $this->perimeters->allowsUnrestrictedScope($perimeter, Resource::REVIEW)) {
            return [];
        }

        $policy = app(ManageNativeSourcePolicyAction::class);
        $requests = [];
        foreach (SourcePolicyRequest::query()->where('source_id', $source->id)->get() as $request) {
            $field = $policy::FIELDS[$request->kind] ?? null;
            if ($field !== null && $policy->mayChange($person, $perimeter, $source, $request->kind)
                && hash_equals($request->configuration_fingerprint, SourcePolicyRequest::fingerprintFor($source, $request->kind))) {
                $value = $request->getRawOriginal($field);
                $requests[] = ['id' => $request->id, 'kind' => $request->kind,
                    'value' => $request->kind === 'sharing' ? (bool) $value : (string) $value, 'sourceName' => $source->name];
            }
        }

        return $requests;
    }

    /** Invoke with the persisted credential binding before taking the organisation and source locks. */
    public function lockCredential(?ApiKey $key, ?string $reviewerId = null): ?ApiKey
    {
        $reviewer = $reviewerId === null ? [] : [$reviewerId];
        if ($key === null) {
            $this->credentials->lock($reviewer, []);

            return null;
        }

        // One call for the reviewer and the owners, so their rows lock in the global order.
        $locked = $this->credentials->lock(array_values(array_unique([...$this->credentials->ownerChain($key->owner_principal_id), ...$reviewer])), [$key->id]);
        $current = $locked['keys']->get($key->id);
        if ($current === null || $current->ceiling_version !== $key->ceiling_version || $current->revoked_at !== null
            || $current->expires_at?->isPast() || ! $current->hasScope(ApiKeyScopeEnum::BrainWrite)
            || ! $this->credentials->isChainActive($current->owner_principal_id, $locked['principals'])) {
            throw $this->forbidden();
        }

        return $current;
    }

    /**
     * The key that vouches for an open proposal, locked for its approval. It can be the grant that
     * replaced the proposing one, whose own access then decides.
     */
    public function lockProposer(Proposal $proposal, string $reviewerId): ?ApiKey
    {
        $proposer = $proposal->apiKey()->useWritePdo()->first();
        $current = $proposer === null ? null : $this->proposers->current($proposer);
        if ($current !== null && ! $current->is($proposer)) {
            // Both rows in one call, in the global order. The approval below then locks only rows it holds.
            $this->credentials->lock(array_values(array_unique([...$this->credentials->ownerChain($current->owner_principal_id), $reviewerId])), [$proposer->id, $current->id]);
        }

        try {
            $locked = $this->lockCredential($current, $reviewerId);
        } catch (ContractException $refusal) {
            $this->proposers->assertCanVouch($proposal);

            throw $refusal;
        }
        // A revocation or another approval of the app can have committed before the locks were taken.
        $this->proposers->assertCanVouch($proposal);

        return $locked;
    }

    /** @return array{person: User, perimeter: PerimeterData} */
    public function author(Proposal $proposal, Source $source, ?Item $current, ?ApiKey $key): array
    {
        if ($proposal->proposed_by_principal_id === null || ($key === null && ! $this->isWebDraft($proposal))) {
            throw $this->forbidden();
        }

        $principal = Principal::query()->useWritePdo()->active()->where('organisation_id', $source->organisation_id)
            ->find($proposal->proposed_by_principal_id);
        if ($principal === null || ($key !== null && ($key->owner_principal_id !== $principal->id || ! $this->proposers->vouchesFor($key, $proposal)
            || ! $this->proposers->isInKeyScope($key, $proposal)))) {
            throw $this->forbidden();
        }

        $person = $key === null ? $principal->user()->useWritePdo()->first() : $key->creator()->useWritePdo()->first();
        $personPrincipal = $key === null ? $principal : $person?->principals()->useWritePdo()->active()
            ->where('organisation_id', $source->organisation_id)->where('type', Principal::HUMAN_TYPE)->first();
        $selected = $personPrincipal === null ? null : $this->scopes->forScope($personPrincipal, $proposal->scope_type, $proposal->scope_id)
            ?? $this->creatorWithinProduct($key, $personPrincipal, $proposal);
        $action = $proposal->action === ProposalActionEnum::Delete ? Resource::DELETE : Resource::WRITE;
        if ($person === null || ! $person->is_active || $selected === null || $selected->role === RoleEnum::Guest
            || $personPrincipal->getRawOriginal('type') !== Principal::HUMAN_TYPE
            || ! $this->actors->forRecipient($person, fn (): bool => $this->allows($selected, $proposal, $source, $current, Resource::WRITE)
                && ($action === Resource::WRITE || $this->allows($selected, $proposal, $source, $current, $action)))) {
            throw $this->forbidden();
        }

        if ($key !== null) {
            $binding = $this->binding($key);
            try {
                $keyPerimeter = $this->scopes->fromApiKey($key);
                if ($key->scope_id !== $proposal->scope_id) {
                    $keyPerimeter = app(PerimeterScopeColumnsService::class)->withinProduct($keyPerimeter, $proposal->scope_id) ?? throw $this->forbidden();
                }
            } catch (InvalidArgumentException) {
                throw $this->forbidden();
            }

            if ($keyPerimeter->role === RoleEnum::Guest || ($action === Resource::DELETE && ! $key->hasScope(ApiKeyScopeEnum::BrainDelete))
                || ! $this->actors->forConsoleCredential($key, fn (): bool => $this->allows($keyPerimeter, $proposal, $source, $current, Resource::WRITE), $binding)) {
                throw $this->forbidden();
            }
        }

        $this->assertDocumentAuthority($proposal, $source, $current, $key, $person, $selected);

        return ['person' => $person, 'perimeter' => $selected];
    }

    /**
     * The creator's access to the scope of a broader key, narrowed to the product of a lesson or its task
     * record. A member has no grant of their own there, but can write in the scope that covers it.
     */
    private function creatorWithinProduct(?ApiKey $key, Principal $creator, Proposal $proposal): ?PerimeterData
    {
        $covering = $key === null || $key->scope_id === $proposal->scope_id ? null : $this->scopes->forScope($creator, $key->scope_type, $key->scope_id);

        return $covering === null ? null : app(PerimeterScopeColumnsService::class)->withinProduct($covering, $proposal->scope_id);
    }

    /** Govern classification and mutations of authoritative content through the same publish checks. */
    private function assertDocumentAuthority(Proposal $proposal, Source $source, ?Item $current, ?ApiKey $key, User $person, PerimeterData $author): void
    {
        $requested = $proposal->action === ProposalActionEnum::Create ? $proposal->frontmatter_changes : null;
        $restoresAuthority = $proposal->action === ProposalActionEnum::Restore
            && $this->restoreTarget($proposal, $source, $current)['target']->getRawOriginal('trust_level') === TrustLevelEnum::Authoritative->value;
        $changesAuthority = in_array($proposal->action, [ProposalActionEnum::Update, ProposalActionEnum::Delete, ProposalActionEnum::Restore], true)
            && $current?->trust_level === TrustLevelEnum::Authoritative;
        if ($requested === null && ! $changesAuthority && ! $restoresAuthority) {
            return;
        }

        if (($key === null ? $author->role !== RoleEnum::Owner : ! $key->hasScope(ApiKeyScopeEnum::BrainPublish))
            || ! $this->actors->forRecipient($person, fn (): bool => $this->allows($author, $proposal, $source, $current, Resource::PUBLISH))) {
            throw new NativeAuthorityRefusedException;
        }

        $trust = TrustLevelEnum::tryFrom((string) ($requested['trust'] ?? 'untrusted'));
        if ($trust === null || $trust->cappedBy($source->trust_level) !== $trust) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The requested document trust exceeds the native store trust ceiling.');
        }
    }

    /** Evaluate and record the reason against the same locked policy that routes the write. */
    public function routingReason(Proposal $proposal, Source $source, ?Item $current, ?ApiKey $key, User $person, PerimeterData $author): string
    {
        $mode = $this->rule($source)['mode'];
        if ($mode !== NativePublishingModeEnum::AlwaysReview && $key !== null) {
            $sensitiveChange = $this->credentialReviewReason($proposal, $source, $current);
            if ($sensitiveChange !== null) {
                return $sensitiveChange;
            }

            if ($this->hasContentRisk($proposal, $source, $current)) {
                return self::CONTENT_REQUIRES_REVIEW;
            }
        }

        return match (true) {
            $mode === NativePublishingModeEnum::AlwaysReview => 'always_review',
            AgentLessonService::isReservedPath($proposal->path) => 'lesson_requires_review',
            $key !== null && ($proposal->action === ProposalActionEnum::Delete
                || ($proposal->action === ProposalActionEnum::Restore && $current === null)) => 'protected_credential_change',
            (bool) $source->getAttribute('native_always_review') => 'source_requires_review',
            $this->hasAreaOverride($source, $proposal, $current) => 'area_requires_review',
            $mode === NativePublishingModeEnum::Direct => 'direct_mode',
            $key !== null && ! $key->hasScope(ApiKeyScopeEnum::BrainPublish) => 'publish_scope_required',
            ! $this->actors->forRecipient($person, fn (): bool => $this->allows($author, $proposal, $source, $current, Resource::PUBLISH)) => 'publisher_access_required',
            default => 'publisher_mode',
        };
    }

    /**
     * Native creates use validated classification, edits preserve it, and restores copy a
     * pinned revision. Review future or conditional policy without evaluating today's applicability.
     * A source demotion suppresses authority on reads and leaves stored trust available for reinstatement.
     */
    private function credentialReviewReason(Proposal $proposal, Source $source, ?Item $current): ?string
    {
        $currentTrust = $current->trust_level ?? TrustLevelEnum::Untrusted;
        $isCurrent = $current === null || $current->status->isCurrent();
        if ($current !== null && $currentTrust === TrustLevelEnum::Authoritative
            && $isCurrent && (in_array($current->type, ['rule', 'decision'], true) || SectionRetrievalService::isRule($current))) {
            return self::GOVERNING_REQUIRES_REVIEW;
        }

        if ($currentTrust === TrustLevelEnum::Authoritative) {
            return self::AUTHORITATIVE_REQUIRES_REVIEW;
        }

        if (! in_array($proposal->action, [ProposalActionEnum::Create, ProposalActionEnum::Restore], true)) {
            return null;
        }

        if ($proposal->action === ProposalActionEnum::Restore) {
            $target = $this->restoreTarget($proposal, $source, $current)['target'];
            $type = $target->getRawOriginal('type');
            $trust = TrustLevelEnum::tryFrom((string) $target->getRawOriginal('trust_level'));
        } else {
            $classification = $proposal->frontmatter_changes;
            $type = $classification['type'] ?? 'note';
            $trust = TrustLevelEnum::tryFrom((string) ($classification['trust'] ?? TrustLevelEnum::Untrusted->value));
        }

        if ($trust === null || ! is_string($type) || ($isCurrent
            && $trust === TrustLevelEnum::Authoritative && in_array($type, ['rule', 'decision'], true))) {
            return self::GOVERNING_REQUIRES_REVIEW;
        }

        if ($trust === TrustLevelEnum::Authoritative) {
            return self::AUTHORITATIVE_REQUIRES_REVIEW;
        }

        return $trust->cappedBy($currentTrust) !== $trust ? 'trust_increase_requires_review' : null;
    }

    /** Review credential-written content before granting either direct publication route. */
    private function hasContentRisk(Proposal $proposal, Source $source, ?Item $current): bool
    {
        if ($proposal->action === ProposalActionEnum::Delete) {
            return false;
        }

        $target = $proposal->action === ProposalActionEnum::Restore ? $this->restoreTarget($proposal, $source, $current)['target'] : null;
        $body = $target?->getRawOriginal('native_markdown') ?? $proposal->body ?? '';
        $statement = $proposal->frontmatter_changes['summary'] ?? '';
        $text = implode("\n", [$target?->metadata['item']['title'] ?? $proposal->title, $proposal->path, $proposal->area, $statement, $body]);

        if ($this->scan->hasHiddenMarkup($text) || $this->scan->hasEmbeddedContent([$text]) || $this->scan->hasInstructionOverride($text)) {
            return true;
        }

        $lines = array_map(static fn (string $line): array => ['type' => 'added', 'text' => $line], explode("\n", $text));
        if ($this->scan->newCommands($lines) !== []) {
            return true;
        }

        $currentText = $proposal->base_revision_id === null ? '' : (string) ItemRevision::query()->useWritePdo()
            ->where('organisation_id', $source->organisation_id)->where('source_id', $source->id)
            ->where('stable_key', $proposal->stable_key)->whereKey($proposal->base_revision_id)->value('native_markdown');

        return $this->scan->newLinks($currentText, $text) !== [];
    }

    public function isDirectReason(string $reason): bool
    {
        return in_array($reason, ['direct_mode', 'publisher_mode'], true);
    }

    public function assertReviewer(PerimeterData $reviewer, User $person, Proposal $proposal, Source $source, ?Item $current, ?int $authorUserId, bool $isAccepting, ?AgentLesson $lesson = null): void
    {
        if (! $this->allows($reviewer, $proposal, $source, $current, Resource::REVIEW)
            || ($isAccepting && $proposal->action === ProposalActionEnum::Delete && ! $this->allows($reviewer, $proposal, $source, $current, Resource::DELETE))) {
            throw $this->forbidden();
        }

        if (($authorUserId === null || $authorUserId === $person->id)
            && ($this->rule($source)['fourEyes'] || ($lesson !== null && $this->hasAlternativeReviewer($person, $proposal, $source, $current, $lesson)))) {
            throw $this->forbidden();
        }
    }

    /**
     * A sole reviewer may approve their own lesson when the scope does not require four-eyes.
     * Without a lesson, reviewers count even when they cannot read its text or evidence now.
     */
    public function hasAlternativeReviewer(User $person, Proposal $proposal, Source $source, ?Item $current, ?AgentLesson $lesson): bool
    {
        $candidates = Principal::query()->useWritePdo()->active()->where('organisation_id', $source->organisation_id)
            ->where('type', Principal::HUMAN_TYPE)->where('user_id', '<>', $person->id)
            ->whereHas('user', fn ($query) => $query->where('is_active', true))->with('user')->lazyById();

        foreach ($candidates as $candidate) {
            $user = $candidate->user;
            $perimeter = $this->scopes->forScope($candidate, $proposal->scope_type, $proposal->scope_id);
            if ($user !== null && $perimeter !== null && $perimeter->role !== RoleEnum::Guest
                && $this->actors->forRecipient($user, fn (): bool => $this->allows($perimeter, $proposal, $source, $current, Resource::WRITE)
                    && $this->allows($perimeter, $proposal, $source, $current, Resource::REVIEW)
                    && ($lesson === null || (app(AgentLessonService::class)->isReadable($perimeter, $lesson)
                        && app(AgentLessonService::class)->hasReadableEvidence($lesson, $perimeter))))) {
                return true;
            }
        }

        return false;
    }

    /** @return array{mode: NativePublishingModeEnum, fourEyes: bool} */
    public function rule(Source $source): array
    {
        foreach (['products' => $source->product_id, 'companies' => $source->company_id, 'organisations' => $source->organisation_id] as $table => $id) {
            if ($id === null) {
                continue;
            }

            $scope = DB::table($table)->useWritePdo()->where('id', $id)->first(['native_publish_mode', 'native_four_eyes']);
            if ($scope?->native_publish_mode !== null) {
                $mode = NativePublishingModeEnum::tryFrom($scope->native_publish_mode) ?? NativePublishingModeEnum::AlwaysReview;

                return ['mode' => $mode, 'fourEyes' => $mode === NativePublishingModeEnum::AlwaysReview && (bool) $scope->native_four_eyes];
            }
        }

        $humans = Principal::query()->useWritePdo()->active()->where('organisation_id', $source->organisation_id)
            ->where('type', Principal::HUMAN_TYPE)->whereHas('user', fn ($user) => $user->where('is_active', true))->count();

        return ['mode' => $humans === 1 ? NativePublishingModeEnum::Direct : NativePublishingModeEnum::Publishers, 'fourEyes' => false];
    }

    /** The source lock fences both review and direct commits against policy and erasure. */
    public function currentItem(Proposal $proposal, Source $source, bool $isReplayingCreate = false, bool $isOccupantIgnored = false): ?Item
    {
        if ($source->provider !== SourceProviderEnum::Native || $source->scope_type !== $proposal->scope_type
            || $source->scopeId() !== $proposal->scope_id || $source->organisation_id !== $proposal->organisation_id
            || $source->company_id !== $proposal->company_id || $source->product_id !== $proposal->product_id
            || $source->getRawOriginal('ingest_state') !== 'active' || $source->getRawOriginal('content_state') !== 'visible') {
            throw $this->forbidden();
        }

        $item = Item::query()->where('organisation_id', $source->organisation_id)->where('source_id', $source->id)
            ->where('stable_key', $proposal->stable_key)->lockForUpdate()->first();
        $isCreate = $proposal->action === ProposalActionEnum::Create && ! $isReplayingCreate;
        if ($isCreate && ! $isOccupantIgnored && ($item !== null || Item::query()->where('source_id', $source->id)->where('path', $proposal->path)->exists()
            || DB::table('source_external_records')->where('source_id', $source->id)->where('record_kind', 'item')
                ->where('location_key', hash('sha256', $proposal->path))->exists())) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The proposal conflicts with the current destination.');
        }

        if ((! $isCreate && $proposal->action !== ProposalActionEnum::Restore && $item === null)
            || ($item !== null && ($item->path !== $proposal->path || $item->personal_data_consent_id !== null
                || (bool) $item->getAttribute('uses_personal_contact_exception')))) {
            throw $this->forbidden();
        }

        $digests = [hash('sha256', $proposal->path)];
        if ($item !== null) {
            $digests[] = hash('sha256', $item->id);
        } elseif ($proposal->action === ProposalActionEnum::Restore) {
            $itemId = ItemRevision::query()->useWritePdo()->where('organisation_id', $source->organisation_id)
                ->where('source_id', $source->id)->whereKey($proposal->base_revision_id)->value('item_id');
            if (is_string($itemId)) {
                $digests[] = hash('sha256', $itemId);
            }
        }
        if (DB::table('erasure_suppressions')->where('organisation_id', $source->organisation_id)->where('provider', 'native')
            ->where(fn ($scope) => $scope->whereNull('company_id')->orWhere('company_id', $source->company_id))
            ->where(fn ($scope) => $scope->whereNull('product_id')->orWhere('product_id', $source->product_id))
            ->where(fn ($expiry) => $expiry->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->whereIn('subject_or_record_digest', $digests)->exists()) {
            throw $this->forbidden();
        }

        return $item;
    }

    /** @return array{base: ItemRevision, target: ItemRevision} */
    public function restoreTarget(Proposal $proposal, Source $source, ?Item $current): array
    {
        $revisions = ItemRevision::query()->useWritePdo()->where('organisation_id', $source->organisation_id)
            ->where('source_id', $source->id)->where('binding_generation', 0)
            ->where('company_id', $source->company_id)->where('product_id', $source->product_id)
            ->where('path', $proposal->path)->where('stable_key', $proposal->stable_key);
        $base = (clone $revisions)->orderByDesc('revision_generation')->first();
        $target = $base === null ? null : $revisions->where('item_id', $base->item_id)->whereNull('withdrawn_at')
            ->whereNull('personal_data_consent_id')->where('uses_personal_contact_exception', false)
            ->whereNotNull('native_markdown')->find($proposal->restore_revision_id);

        if ($target === null || $base->id !== $proposal->base_revision_id || $target->id === $base->id
            || $base->getRawOriginal('withdrawn_at') !== null
            || $base->getRawOriginal('personal_data_consent_id') !== null || (bool) $base->getRawOriginal('uses_personal_contact_exception')
            || $target->getRawOriginal('visibility') !== $base->getRawOriginal('visibility')
            || $target->getRawOriginal('visibility') !== ($current->visibility ?? $source->default_visibility)->value
            || ($current === null && ($base->getRawOriginal('native_action') !== 'delete'
                || Item::query()->where('source_id', $source->id)->where('path', $proposal->path)->exists()))
            || ($current !== null && ($base->item_id !== $current->id || (int) $base->getRawOriginal('revision_generation') !== (int) $current->getRawOriginal('revision_generation')))) {
            throw new ContractException(ContractErrorCodeEnum::StaleBase, 'The native revision is no longer available for restore.');
        }

        return ['base' => $base, 'target' => $target];
    }

    private function allows(PerimeterData $perimeter, Proposal $proposal, Source $source, ?Item $current, string $action): bool
    {
        $currentArea = $this->currentArea($proposal, $source, $current);
        $area = $proposal->area ?? $currentArea ?? 'inbox';
        $visibility = $current->visibility ?? $source->default_visibility;

        return $this->perimeters->allowsLocation($perimeter, $action, $area, $proposal->path, $visibility, $source->id)
            && ($currentArea === null || $currentArea === $area
                || $this->perimeters->allowsLocation($perimeter, $action, $currentArea, $proposal->path, $visibility, $source->id))
            && ($proposal->action !== ProposalActionEnum::Restore
                || $this->perimeters->restrict(ItemRevision::query(), $perimeter)
                    ->where('organisation_id', $source->organisation_id)->where('source_id', $source->id)
                    ->whereKey($proposal->restore_revision_id)->exists());
    }

    private function hasAreaOverride(Source $source, Proposal $proposal, ?Item $current): bool
    {
        return DB::table('native_review_areas')->where('organisation_id', $source->organisation_id)
            ->where(fn ($scope) => $scope->whereNull('company_id')->orWhere('company_id', $source->company_id))
            ->where(fn ($scope) => $scope->whereNull('product_id')->orWhere('product_id', $source->product_id))
            ->whereIn('area', [$proposal->area ?? $current->area ?? 'inbox', $this->currentArea($proposal, $source, $current)])->exists();
    }

    private function currentArea(Proposal $proposal, Source $source, ?Item $current): ?string
    {
        if ($current !== null || $proposal->action !== ProposalActionEnum::Restore || $proposal->base_revision_id === null) {
            return $current?->area;
        }

        return ItemRevision::query()->useWritePdo()->where('organisation_id', $source->organisation_id)->where('source_id', $source->id)
            ->where('stable_key', $proposal->stable_key)->where('path', $proposal->path)->whereKey($proposal->base_revision_id)->value('area');
    }

    private function isWebDraft(Proposal $proposal): bool
    {
        return $proposal->api_key_id === null && $proposal->getRawOriginal('client_kind') === 'web';
    }

    /** The live grant behind a connected app's key, to evaluate the key outside its own request. */
    public function binding(ApiKey $key): ?GrantBindingData
    {
        if ($key->oauth_client_id === null) {
            return null;
        }

        $binding = DB::table(GrantBindingData::TABLE)->useWritePdo()->where('grant_id', $key->id)
            ->where('organisation_id', $key->organisation_id)->where('principal_id', $key->owner_principal_id)
            ->where('ceiling_principal_id', $key->ceiling_principal_id)->where('ceiling_version', $key->ceiling_version)
            ->whereNull('revoked_at')->first();
        if ($binding === null) {
            throw $this->forbidden();
        }

        return new GrantBindingData($binding->grant_id, $binding->principal_id, $binding->ceiling_principal_id, $binding->organisation_id, $binding->ceiling_version);
    }

    private function forbidden(): ContractException
    {
        return new ContractException(ContractErrorCodeEnum::Forbidden, 'The proposal cannot be published with the current access.');
    }
}
