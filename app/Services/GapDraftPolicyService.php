<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\ProposeBrainChangeAction;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Support\FrontmatterParser;
use App\Data\BrainGrantData;
use App\Data\McpReviewActorData;
use App\Data\ProposeBrainChangeData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Exceptions\GapDraftAudienceException;
use App\Exceptions\ProposalConflictException;
use App\Models\EvidenceDependency;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\ProposalCitation;
use App\Models\Source;
use App\Services\Authorization\BrainGrantService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\Authorization\SharedSourceReadService;
use App\Services\Mcp\McpReviewAccessService;
use Illuminate\Support\Collection;

/**
 * What a draft made from a gap may change and quote (#753). The server decides from stored
 * records: an agent's description of its own change is never evidence.
 */
final readonly class GapDraftPolicyService
{
    public function __construct(
        private McpReviewAccessService $access,
        private ProposalContentScreeningService $screening,
        private SharedSourceReadService $shared,
        private BrainGrantService $grants,
        private FrontmatterParser $frontmatter,
    ) {}

    /** The writable item an update names by source and path, or null for a new document. */
    public function target(McpReviewActorData $actor, #[\SensitiveParameter] ProposeBrainChangeData $change): ?Item
    {
        if ($change->action === ProposalActionEnum::Create) {
            return null;
        }

        $itemId = Item::query()->useWritePdo()->where('organisation_id', $actor->key->organisation_id)
            ->where('source_id', $change->sourceId)->where('path', $change->path)->value('id');
        $visible = is_string($itemId) ? $this->access->visibleItemIds($actor, [$itemId], BrainResourceRegistryService::WRITE) : [];

        return ($visible === [] ? null : Item::query()->useWritePdo()->find($visible[0]))
            ?? throw new ContractException(ContractErrorCodeEnum::NotFound, 'No item at this source and path in your perimeter. Re-read the brain.');
    }

    /**
     * Rules and decisions are refused whatever their status or trust: editing one could bring a
     * retired policy back. A draft cannot carry frontmatter, so every other file keeps its class.
     *
     * @throws ContractException
     */
    public function assertNotGoverning(?Item $target, #[\SensitiveParameter] ProposeBrainChangeData $change): void
    {
        if ($target !== null && $this->isGoverningKind($target)) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A gap draft cannot change a rule or a decision. Record the gap as unanswered so an owner can write the change.');
        }

        if (preg_match('/\A[\s\p{Z}\p{C}]*---/u', $change->body ?? '') !== 0) {
            throw new ContractException(ContractErrorCodeEnum::InvalidFrontmatter, 'A gap draft cannot contain frontmatter. Send only the Markdown text.');
        }
    }

    /**
     * Checks every citation against the live sections, inside the transaction that stores them.
     *
     * @param  list<array{item_id: string, anchor: string, section_hash: string, quote: string}>  $citations
     * @return list<ProposalCitation> Unsaved, without their proposal.
     *
     * @throws ContractException
     */
    public function citations(McpReviewActorData $actor, #[\SensitiveParameter] array $citations, Proposal $proposal, Source $source, ?Item $target): array
    {
        $audience = $this->grants->audienceIn($source->organisation_id);
        /** @var Collection<string, Product> $products */
        $products = Product::query()->useWritePdo()->whereKey($audience->where('scopeType', ScopeTypeEnum::Product)->pluck('scopeId')->all())->get()->keyBy('id');
        $itemIds = array_values(array_unique(array_column($citations, 'item_id')));
        $items = Item::query()->useWritePdo()->whereKey($this->access->visibleItemIds($actor, $itemIds))->with('source')->get()->keyBy('id');
        if ($items->count() !== count($itemIds)) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'A cited item is not in your perimeter. Re-read the sources.');
        }

        $this->screening->assertSafe(array_column($citations, 'quote'));
        $isNativeOnly = self::isNativeOnly($source->organisation_id);
        $hasIndependentEvidence = false;
        $hasAudienceMismatch = false;
        $checked = [];

        foreach ($citations as $citation) {
            /** @var Item $item */
            $item = $items->get($citation['item_id']);
            $section = $this->checkedSection($citation);

            if (! $this->isReadableByAudienceOf($item, $source, $target) || ! $this->isInsideReaderLimits($item, $proposal, $source, $target, $audience, $products)) {
                $hasAudienceMismatch = true;
            }

            $hasIndependentEvidence = $hasIndependentEvidence || $this->isIndependentEvidence($item, $proposal, $isNativeOnly);

            $checked[] = (new ProposalCitation)->forceFill([
                'organisation_id' => $item->organisation_id,
                'item_id' => $item->id,
                'item_revision_id' => ItemRevision::query()->useWritePdo()->where('organisation_id', $item->organisation_id)
                    ->where('source_id', $item->source_id)->where('item_id', $item->id)->whereNull('withdrawn_at')
                    ->orderByDesc('binding_generation')->orderByDesc('revision_generation')->orderByDesc('id')->value('id'),
                'anchor' => $section->anchor,
                'section_hash' => $citation['section_hash'],
                'quote' => $citation['quote'],
            ]);
        }

        if ($hasAudienceMismatch) {
            throw new GapDraftAudienceException($this->suggestedAudience($actor, $proposal, $source, $items->values(), $audience, $products));
        }

        if (! $hasIndependentEvidence) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A draft needs independent reference or authoritative evidence outside its target, task records and agent lessons.');
        }

        return $checked;
    }

    /**
     * Verify the original section and quote after the caller has checked its item visibility.
     *
     * @param  array{item_id: string, anchor: string, section_hash: string, quote: string}  $citation
     */
    public function checkedSection(array $citation): ItemSection
    {
        $section = ItemSection::query()->useWritePdo()->where('item_id', strtolower($citation['item_id']))->where('anchor', $citation['anchor'])->first();
        $hash = ItemSection::hashOf($section?->markdown);
        if ($section === null || $section->markdown === null || $hash === null) {
            throw new ContractException(ContractErrorCodeEnum::SectionMissing, 'A cited section is not available. Re-read the item.');
        }
        if (! hash_equals($hash, $citation['section_hash'])) {
            throw new ContractException(ContractErrorCodeEnum::StaleBase, 'A cited section changed since you read it. Re-read it and check that it still supports the answer.');
        }
        if (! str_contains($section->markdown, $citation['quote'])) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A quote does not appear word for word in its cited section.');
        }

        return $section;
    }

    /**
     * Intersect the citation scopes and visibility ceilings. A sibling product or client cannot
     * be suggested where reaching it would require widening or sharing a cited item.
     *
     * @param  Collection<int, Item>  $items
     * @param  Collection<int, BrainGrantData>  $audience
     * @param  Collection<string, Product>  $products
     * @return array{scope_type: string, scope_id: string, visibility: string}|null
     */
    private function suggestedAudience(McpReviewActorData $actor, Proposal $proposal, Source $source, Collection $items, Collection $audience, Collection $products): ?array
    {
        $companyIds = $items->pluck('company_id')->push($source->company_id)->filter()->unique()->values();
        $productIds = $items->pluck('product_id')->push($source->product_id)->filter()->unique()->values();
        if ($companyIds->count() > 1 || $productIds->count() > 1) {
            return null;
        }

        $productId = $productIds->first();
        $companyId = $companyIds->first();
        $visibility = $actor->keyPerimeter->maxVisibility;
        if (in_array($actor->personPerimeter->maxVisibility, $visibility->widerLevels(), true)) {
            $visibility = $actor->personPerimeter->maxVisibility;
        }

        $destination = clone $source;
        $destination->forceFill([
            'company_id' => $companyId,
            'product_id' => $productId,
            'default_visibility' => $visibility,
            'is_shared' => false,
        ]);
        if (! $items->every(fn (Item $item): bool => $this->isReadableByAudienceOf($item, $destination, null)
            && $this->isInsideReaderLimits($item, $proposal, $destination, null, $audience, $products))) {
            return null;
        }

        $scopeId = $productId ?? $companyId ?? $source->organisation_id;

        return [
            'scope_type' => match (true) {
                $productId !== null => ScopeTypeEnum::Product->value,
                $companyId !== null => ScopeTypeEnum::Company->value,
                default => ScopeTypeEnum::Organisation->value,
            },
            'scope_id' => $scopeId,
            'visibility' => $visibility->value,
        ];
    }

    /** A task record and the draft's target can provide context but cannot establish its answer. */
    private function isIndependentEvidence(Item $item, Proposal $proposal, bool $isNativeOnly): bool
    {
        return ($item->source_id !== $proposal->source_id || $item->path !== $proposal->path)
            && self::canSupportDraft($item, $isNativeOnly);
    }

    public static function isNativeOnly(?string $organisationId): bool
    {
        return $organisationId !== null && ! Source::query()->useWritePdo()->where('organisation_id', $organisationId)
            ->where('provider', '<>', SourceProviderEnum::Native)->exists();
    }

    /** Whether a cited item could count as independent evidence before choosing the draft target. */
    public static function canSupportDraft(Item $item, bool $isNativeOnly): bool
    {
        $hasReferenceTrust = $item->trust_level->cappedBy($item->source->trust_level ?? TrustLevelEnum::Untrusted) !== TrustLevelEnum::Untrusted;

        // Native-only stores can still submit independent native notes to the existing signed-in review.
        // A previously trusted item on a demoted source does not qualify as a default-untrusted note.
        $isNativeNote = $isNativeOnly && $item->source?->provider === SourceProviderEnum::Native
            && $item->trust_level === TrustLevelEnum::Untrusted && ! SectionRetrievalService::isRule($item)
            && in_array($item->type, ['note', 'reference'], true);

        return ! AgentLessonService::isReservedPath($item->path)
            && ! AgentLessonTaskRecordService::isTaskRecordPath($item->path)
            && ($hasReferenceTrust || $isNativeNote);
    }

    /**
     * Whether everyone who will read the draft can already read the cited item. Company and
     * organisation content reaches a product only through inheritance, and never a sideways scope.
     */
    private function isReadableByAudienceOf(Item $cited, Source $source, ?Item $target): bool
    {
        $visibility = $target->visibility ?? $source->default_visibility;
        if (in_array($visibility, $cited->visibility->widerLevels(), true) || ($source->is_shared && ! $cited->source?->is_shared)) {
            return false;
        }

        if ($cited->company_id === $source->company_id && $cited->product_id === $source->product_id) {
            return true;
        }

        $isInherited = $source->product_id === null
            || Product::query()->useWritePdo()->whereKey($source->product_id)->where('inherits_from_parent', true)->exists();
        $isShared = $source->company_id !== null
            && $this->shared->sourcesFor($source->organisation_id, $source->company_id)->whereKey($cited->source_id)->exists();

        return $isInherited && ($isShared || ($source->product_id !== null && $cited->product_id === null
            && ($cited->company_id === null || $cited->company_id === $source->company_id)));
    }

    /**
     * Area and folder limits differ by grant. Everyone whose grant reaches the draft must also reach
     * the cited item, through that grant or another one of the same person, agent or group.
     *
     * @param  Collection<int, BrainGrantData>  $audience
     * @param  Collection<string, Product>  $products
     */
    private function isInsideReaderLimits(Item $cited, Proposal $proposal, Source $source, ?Item $target, Collection $audience, Collection $products): bool
    {
        $area = $target->area ?? $proposal->area ?? 'inbox';
        $visibility = $target->visibility ?? $source->default_visibility;

        return $audience->groupBy(static fn (BrainGrantData $grant): string => $grant->subjectKind?->value.':'.$grant->subjectId)
            ->every(fn (Collection $grants): bool => ! $grants->contains(fn (BrainGrantData $grant): bool => $grant->admits($area, $proposal->path, $visibility)
                    && $this->reaches($grant, $source->company_id, $source->product_id, $source, $products))
                || $grants->contains(fn (BrainGrantData $grant): bool => $grant->admits($cited->area, $cited->path, $cited->visibility)
                    && $this->reaches($grant, $cited->company_id, $cited->product_id, $cited->source, $products)));
    }

    /** @param Collection<string, Product> $products */
    private function reaches(BrainGrantData $grant, ?string $companyId, ?string $productId, ?Source $source, Collection $products): bool
    {
        $product = $grant->scopeType === ScopeTypeEnum::Product ? $products->get($grant->scopeId) : null;
        $isShared = $source?->is_shared === true && $source->company_id !== null && $source->product_id === null;

        return match ($grant->scopeType) {
            ScopeTypeEnum::Organisation => true,
            ScopeTypeEnum::Company => $companyId === $grant->scopeId || $isShared,
            ScopeTypeEnum::Product => $product !== null && ($productId === $product->id
                || ($productId === null && $product->inherits_from_parent && ($companyId === null || $companyId === $product->company_id || $isShared))),
        };
    }

    /**
     * A removal commits before its waiting drafts are withdrawn, and an accepted one can wait for its
     * commit to the repository. Neither may publish text whose source is gone.
     */
    public function hasLiveEvidence(Proposal $proposal): bool
    {
        $citedIds = EvidenceDependency::query()->useWritePdo()->where('proposal_id', $proposal->id)->where('is_direct', true)->get()
            ->map(static fn (EvidenceDependency $dependency): string => $dependency->cited_item_id)->all();

        // Lock the rows, which an aggregate cannot do on PostgreSQL.
        $live = Item::query()->useWritePdo()->where('organisation_id', $proposal->organisation_id)->whereKey($citedIds)
            ->with('source')->sharedLock()->get();
        $isNativeOnly = self::isNativeOnly($proposal->organisation_id);

        return $live->count() === count(array_unique($citedIds))
            && $live->contains(fn (Item $item): bool => $this->isIndependentEvidence($item, $proposal, $isNativeOnly));
    }

    public static function isGapDraft(Proposal $proposal): bool
    {
        return $proposal->getAttribute('native_routing_reason') === ProposeBrainChangeAction::GAP_DRAFT_REQUIRES_REVIEW;
    }

    /**
     * A file can become a rule or decision after the draft was saved, through frontmatter alone,
     * which no content hash covers. Checked on the file in the repository before anything is written.
     *
     * @throws ProposalConflictException
     */
    public function assertStillApplies(Proposal $proposal, string $currentContents): void
    {
        if (! self::isGapDraft($proposal)) {
            return;
        }

        if (! $this->hasLiveEvidence($proposal)) {
            throw new ProposalConflictException('A source this draft cites was removed or the draft no longer has independent evidence. Write the change again from current sources.');
        }

        $parsed = $this->frontmatter->parse($currentContents);
        $type = $parsed['frontmatter']['type'] ?? null;

        // Severity makes a legacy note in the rules area a rule, so any severity stops the draft.
        if ($parsed['parse_error'] || isset($parsed['frontmatter']['severity'])
            || (is_string($type) && in_array(strtolower(trim($type)), ['rule', 'decision'], true))) {
            throw new ProposalConflictException('The file is now a rule or a decision. A gap draft cannot change it. Open an ordinary proposal instead.');
        }
    }

    /** The same check on the indexed item, so a reviewer learns it before the gaps convert. */
    public function assertTargetNotGoverning(Proposal $proposal): void
    {
        $item = self::isGapDraft($proposal) ? Item::query()->useWritePdo()->where('organisation_id', $proposal->organisation_id)
            ->where('source_id', $proposal->source_id)->where('path', $proposal->path)->first() : null;
        if ($item !== null && $this->isGoverningKind($item)) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The target is now a rule or a decision. A gap draft cannot change it. Reject the draft and open an ordinary proposal.');
        }
    }

    private function isGoverningKind(Item $item): bool
    {
        return in_array($item->type, ['rule', 'decision'], true) || SectionRetrievalService::isRule($item);
    }

    /** New documents go to the native store, where they start as untrusted notes. */
    public function assertDestination(Source $source, #[\SensitiveParameter] ProposeBrainChangeData $change): void
    {
        if ($change->action === ProposalActionEnum::Create && $source->provider !== SourceProviderEnum::Native) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A new document from a gap goes to the native store. Omit source_id.');
        }
    }
}
