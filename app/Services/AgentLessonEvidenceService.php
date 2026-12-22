<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ItemStatusEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Source;
use App\Models\VaultVersion;
use App\Services\Authorization\BrainPerimeterQueryService;
use Illuminate\Support\Facades\DB;

/** Evidence pins require access to both the exact revision and its current item. */
final readonly class AgentLessonEvidenceService
{
    public function __construct(private BrainPerimeterQueryService $perimeters) {}

    /**
     * @param  list<array{item_id: string, revision_id: string, anchor?: string}>  $references
     * @return list<array{item_id: string, revision_id: string, anchor?: string}>|null
     */
    public function readable(array $references, string $organisationId, PerimeterData $perimeter): ?array
    {
        if ($references === [] || count($references) > 3 || count(array_unique(array_column($references, 'item_id'))) !== count($references)) {
            return null;
        }

        $itemIds = array_column($references, 'item_id');
        $revisionIds = array_column($references, 'revision_id');
        $vaultId = VaultVersion::query()->useWritePdo()->where('organisation_id', $organisationId)
            ->whereNotNull('sequence')->orderByDesc('sequence')->value('id');
        $currentPins = DB::table('vault_version_items')->useWritePdo()->where('vault_version_id', $vaultId)
            ->whereIn('item_id', $itemIds)->pluck('item_revision_id', 'item_id');
        $items = $this->perimeters->restrict(Item::query(), $perimeter, shouldUseRecordLookup: true, recordIds: $itemIds)
            ->where('organisation_id', $organisationId)->whereIn('id', $itemIds)
            ->where(fn ($normal) => $normal->where('path', 'not like', AgentLessonService::PATH_PREFIX.'%')
                ->orWhereIn('source_id', Source::query()->where('provider', '<>', SourceProviderEnum::Native->value)->select('id')))
            ->where('status', ItemStatusEnum::Active->value)->whereNull('personal_data_consent_id')->get()->keyBy('id');
        $revisions = $this->perimeters->restrict(ItemRevision::query(), $perimeter, shouldUseRecordLookup: true, recordIds: $revisionIds)
            ->where('organisation_id', $organisationId)->whereIn('id', $revisionIds)
            ->whereNull('withdrawn_at')->whereNull('personal_data_consent_id')->get()->keyBy('id');

        foreach ($references as $reference) {
            $item = $items->get($reference['item_id']);
            $revision = $revisions->get($reference['revision_id']);
            $anchor = $reference['anchor'] ?? null;
            if ($item === null || $revision === null
                || $currentPins->get($item->id) !== $revision->id
                || $revision->item_id !== $item->id || $revision->getRawOriginal('source_id') !== $item->source_id
                || (int) $revision->getRawOriginal('revision_generation') !== (int) $item->getRawOriginal('revision_generation')
                || ($revision->metadata['item']['content_hash'] ?? null) !== $item->content_hash
                || ($anchor !== null && ! $this->hasAnchor($revision, $anchor))) {
                return null;
            }
        }

        return $references;
    }

    private function hasAnchor(ItemRevision $revision, string $anchor): bool
    {
        return in_array($anchor, array_column($revision->metadata['sections'], 'anchor'), true)
            || ($revision->getRawOriginal('native_markdown') !== null && ItemSection::query()->useWritePdo()
                ->where('item_id', $revision->item_id)->where('anchor', $anchor)->exists());
    }

    /** @param list<array{item_id: string, revision_id: string, anchor?: string}> $references */
    public function assertReadable(array $references, string $organisationId, PerimeterData $perimeter): void
    {
        if ($this->readable($references, $organisationId, $perimeter) === null) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Pin one to three current task records available in your perimeter.');
        }
    }
}
