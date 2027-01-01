<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\SectionData;
use App\Brain\Support\IndexStringService;
use App\Jobs\EmbedItemSectionJob;
use App\Models\Item;
use App\Services\SearchIndexWriterService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/** Projects the native revision into the live section and search indexes. */
final readonly class IndexNativeItemSectionsAction
{
    public function __construct(private SearchIndexWriterService $search) {}

    /**
     * Requires the caller's organisation transaction.
     *
     * @param  list<SectionData>  $sections
     */
    public function execute(Item $item, array $sections): void
    {
        $this->search->batchSections($item->id, function () use ($item, $sections): void {
            $this->search->deleteByItemIds([$item->id]);
            $item->sections()->whereNull('lesson_revision_id')->delete();
            foreach ($sections as $section) {
                $attributes = $section->toArray();
                $attributes['anchor'] = IndexStringService::fit($section->anchor);
                $attributes['heading'] = IndexStringService::fit($section->heading);
                $stored = $item->sections()->updateOrCreate(['anchor' => $attributes['anchor']], [
                    ...$attributes,
                    'organisation_id' => $item->organisation_id,
                    'company_id' => $item->company_id,
                    'product_id' => $item->product_id,
                ]);
                // Replacement sections have new identities, so a delayed job cannot index the old generation.
                if (config('ai.embeddings.enabled')) {
                    // Queue failures after the keyword index commits must leave the publication successful.
                    $embeddingJob = (new EmbedItemSectionJob($stored->id))->beforeCommit();
                    DB::afterCommit(static fn () => rescue(static fn () => Bus::dispatch($embeddingJob)));
                }
            }
        });
    }
}
