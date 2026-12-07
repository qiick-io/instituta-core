<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Item;
use App\Models\ItemLink;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\StructuredRow;
use App\Models\StructuredTable;
use App\Models\VaultVersion;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/** Serializes publication and records immutable item membership alongside the live index. */
final class PublishVaultSnapshotAction
{
    /** Acquires the organisation lock, held by the caller's transaction through publication. */
    public function begin(Source $source, string $commit): VaultVersion
    {
        Organisation::query()->lockForUpdate()->findOrFail($source->organisation_id);
        $latest = VaultVersion::query()->where('organisation_id', $source->organisation_id)
            ->whereNotNull('sequence')->orderByDesc('sequence')->first();
        $sequence = ($latest->sequence ?? 0) + 1;

        return VaultVersion::query()->create([
            'organisation_id' => $source->organisation_id,
            'label' => 'instituta@v'.$sequence,
            'sequence' => $sequence,
            'source_commits' => [...($latest->source_commits ?? []), $source->id => $commit],
        ]);
    }

    /** Copies unchanged sources and adds the source's final item revisions before commit. */
    public function complete(VaultVersion $vault, Source $source): void
    {
        $previous = VaultVersion::query()->where('organisation_id', $source->organisation_id)
            ->where('sequence', '<', $vault->sequence)->orderByDesc('sequence')->first();

        if ($previous !== null) {
            DB::table('vault_version_items')->insertUsing(['vault_version_id', 'item_id', 'item_revision_id'],
                DB::table('vault_version_items as previous')
                    ->join('item_revisions', 'item_revisions.id', '=', 'previous.item_revision_id')
                    ->where('previous.vault_version_id', $previous->id)
                    ->where('item_revisions.source_id', '!=', $source->id)
                    ->selectRaw('? as vault_version_id, previous.item_id, previous.item_revision_id', [$vault->id]),
            );
        }

        Item::query()->where('source_id', $source->id)->with(['sections', 'structuredTables.rows', 'outboundLinks'])
            ->chunkById(100, function ($items) use ($vault): void {
                $memberships = [];

                foreach ($items as $item) {
                    $revision = $this->revision($item);
                    $memberships[] = ['vault_version_id' => $vault->id, 'item_id' => $item->id, 'item_revision_id' => $revision->getKey()];
                }

                DB::table('vault_version_items')->insert($memberships);
            });

        $vault->forceFill(['created_at' => now()])->save();
    }

    private function revision(Item $item): ItemRevision
    {
        $metadata = [
            'item' => Arr::except($item->getAttributes(), ['created_at', 'updated_at', 'identity_hash']),
            'sections' => $item->sections->sortBy('position')->values()->map(static fn (ItemSection $section): array => Arr::only($section->getAttributes(), ['anchor', 'heading', 'level', 'position', 'body', 'markdown', 'token_estimate', 'blocks']))->all(),
            'tables' => $item->structuredTables->sortBy('position')->values()->map(static fn (StructuredTable $table): array => [
                ...Arr::only($table->getAttributes(), ['table_key', 'columns', 'position']),
                'rows' => $table->rows->sortBy('position')->values()->map(static fn (StructuredRow $row): array => Arr::only($row->getAttributes(), ['values', 'position']))->all(),
            ])->all(),
            'links' => $item->outboundLinks->sortBy(['target', 'relation', 'to_item_id'])->values()->map(static fn (ItemLink $link): array => Arr::only($link->getAttributes(), ['from_item_id', 'to_item_id', 'target', 'relation', 'origin']))->all(),
        ];

        return ItemRevision::query()->firstOrCreate([
            'item_id' => $item->id,
            'revision_hash' => hash('sha256', json_encode($metadata, JSON_THROW_ON_ERROR)),
        ], [
            ...Arr::only($item->getAttributes(), ['source_id', 'organisation_id', 'company_id', 'product_id', 'stable_key', 'path', 'area', 'visibility', 'type', 'resolution_key', 'trust_level', 'severity', 'personal_data_consent_id']),
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
