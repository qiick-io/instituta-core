<?php

declare(strict_types=1);

namespace App\Data;

use Illuminate\Support\Carbon;

/** What one bounded batch of an activity erasure did. */
final readonly class ActivityErasureBatchData
{
    /**
     * @param  int  $lastId  The last entry looked at. The next batch starts after it.
     * @param  Carbon|null  $heldUntil  When the first legal hold on an entry of this batch ends.
     */
    public function __construct(
        public int $lastId,
        public int $anonymised,
        public ?Carbon $heldUntil,
        public bool $hasMore,
    ) {}
}
