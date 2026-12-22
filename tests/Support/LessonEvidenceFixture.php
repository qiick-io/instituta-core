<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Actions\PublishVaultSnapshotAction;
use App\Brain\Enums\ItemStatusEnum;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\Source;
use Illuminate\Support\Facades\DB;

final class LessonEvidenceFixture
{
    /** @return array{item_id: string, revision_id: string} */
    public static function create(Source $source, string $path = 'task-records/return-handoff.md'): array
    {
        $item = Item::factory()->create([
            'source_id' => $source->id,
            'organisation_id' => $source->organisation_id,
            'company_id' => $source->company_id,
            'product_id' => $source->product_id,
            'status' => ItemStatusEnum::Active,
            'title' => 'Fictional handoff record',
            'summary' => 'A fictional task record for review.',
            'path' => $path,
            'stable_key' => $path,
        ]);
        $revision = ItemRevision::query()->create([
            ...$item->only(['source_id', 'organisation_id', 'company_id', 'product_id', 'stable_key', 'path', 'visibility', 'type', 'area', 'status', 'trust_level']),
            'item_id' => $item->id,
            'revision_hash' => $item->content_hash,
            'metadata' => ['item' => $item->getAttributes(), 'sections' => [], 'tables' => [], 'links' => []],
            'created_at' => now(),
        ]);
        DB::transaction(fn () => app(PublishVaultSnapshotAction::class)->publishNativeRevision($source, $revision, false));

        return ['item_id' => $item->id, 'revision_id' => $revision->id];
    }
}
