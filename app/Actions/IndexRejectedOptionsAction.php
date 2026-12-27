<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\RejectedOptionData;
use App\Models\Item;
use App\Models\RejectedOption;

/**
 * Rebuilds the rejected options of one item from its stored frontmatter, at sync and at native publication.
 * Only decisions keep them. A malformed list stores none and the health check reports it, so a sync never stops.
 */
final class IndexRejectedOptionsAction
{
    public function execute(Item $item): void
    {
        RejectedOption::query()->where('item_id', $item->id)->delete();
        if ($item->type !== 'decision') {
            return;
        }

        foreach (RejectedOptionData::listFromFrontmatter($item->frontmatter) as $option) {
            RejectedOption::query()->create([
                'organisation_id' => $item->organisation_id,
                'company_id' => $item->company_id,
                'product_id' => $item->product_id,
                'source_id' => $item->source_id,
                'item_id' => $item->id,
                'option_key' => $option->key,
                'option' => $option->option,
                'reason' => $option->reason,
                'reconsider_when' => $option->reconsiderWhen,
                'aliases' => $option->aliases === [] ? null : $option->aliases,
                'reopened_by' => $option->reopenedBy,
            ]);
        }
    }
}
