<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\McpReviewActorData;
use App\Data\ProposeBrainChangeData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Product;
use App\Models\ProposalCitation;
use App\Models\Source;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\Authorization\SharedSourceReadService;
use App\Services\Mcp\McpReviewAccessService;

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
        if ($target !== null && (in_array($target->type, ['rule', 'decision'], true) || SectionRetrievalService::isRule($target))) {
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
    public function citations(McpReviewActorData $actor, #[\SensitiveParameter] array $citations, Source $source, ?Item $target): array
    {
        $itemIds = array_values(array_unique(array_column($citations, 'item_id')));
        $items = Item::query()->useWritePdo()->whereKey($this->access->visibleItemIds($actor, $itemIds))->with('source')->get()->keyBy('id');
        if ($items->count() !== count($itemIds)) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'A cited item is not in your perimeter. Re-read the sources.');
        }

        $this->screening->assertSafe(array_column($citations, 'quote'));
        $hasIndependentEvidence = false;
        $checked = [];

        foreach ($citations as $citation) {
            /** @var Item $item */
            $item = $items->get($citation['item_id']);
            $section = ItemSection::query()->useWritePdo()->where('item_id', $item->id)->where('anchor', $citation['anchor'])->first();
            $sectionHash = ItemSection::hashOf($section?->markdown);

            if ($section === null || $section->markdown === null || $sectionHash === null) {
                throw new ContractException(ContractErrorCodeEnum::SectionMissing, 'A cited section is not available. Re-read the item.');
            }

            if (! hash_equals($sectionHash, $citation['section_hash'])) {
                throw new ContractException(ContractErrorCodeEnum::StaleBase, 'A cited section changed since you read it. Re-read it and check that it still supports the draft.');
            }

            if (! str_contains($section->markdown, $citation['quote'])) {
                throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A quote does not appear word for word in its cited section.');
            }

            if (! $this->isReadableByAudienceOf($item, $source, $target)) {
                throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A cited item has a narrower audience than the draft. Choose another target or record the gap as unanswered.');
            }

            $hasIndependentEvidence = $hasIndependentEvidence
                || ($item->id !== $target?->id && ! AgentLessonService::isReservedPath($item->path));

            $checked[] = (new ProposalCitation)->forceFill([
                'organisation_id' => $item->organisation_id,
                'item_id' => $item->id,
                'item_revision_id' => ItemRevision::query()->useWritePdo()->where('organisation_id', $item->organisation_id)
                    ->where('source_id', $item->source_id)->where('item_id', $item->id)->whereNull('withdrawn_at')
                    ->orderByDesc('binding_generation')->orderByDesc('revision_generation')->orderByDesc('id')->value('id'),
                'anchor' => $section->anchor,
                'section_hash' => $sectionHash,
                'quote' => $citation['quote'],
            ]);
        }

        if (! $hasIndependentEvidence) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A draft needs evidence outside its own target and agent lessons.');
        }

        return $checked;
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

    /** New documents go to the native store, where they start as untrusted notes. */
    public function assertDestination(Source $source, #[\SensitiveParameter] ProposeBrainChangeData $change): void
    {
        if ($change->action === ProposalActionEnum::Create && $source->provider !== SourceProviderEnum::Native) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A new document from a gap goes to the native store. Omit source_id.');
        }
    }
}
