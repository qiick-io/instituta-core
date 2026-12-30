<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\ItemRevision;
use App\Services\RevisionSearchIndexService;

/** Revisions never change their text, so their search words are written once on creation. */
final readonly class ItemRevisionObserver
{
    public function __construct(private RevisionSearchIndexService $index) {}

    public function created(ItemRevision $revision): void
    {
        $this->index->index($revision);
    }
}
