<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One source of a gap draft or of the item it published, cited or inherited from a cited item
 * (#753). It holds identifiers only and outlives both items.
 *
 * @property string $id
 * @property string $organisation_id
 * @property string|null $proposal_id
 * @property string $cited_item_id
 * @property string|null $derived_item_id Set when a person accepts the draft.
 * @property bool $is_direct Whether the draft quotes the item itself.
 */
final class EvidenceDependency extends Model
{
    use HasUuids;
}
