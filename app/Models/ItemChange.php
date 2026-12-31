<?php

declare(strict_types=1);

namespace App\Models;

use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ItemChangeKindEnum;
use App\Models\Concerns\AppliesPerimeterScopeTrait;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One change a sync made to one item (#228): created, updated (with the sections whose content
 * changed) or removed. Rows outlive removed items, so agents learn about deletions too.
 *
 * @property string $id
 * @property string $organisation_id
 * @property string|null $company_id
 * @property string|null $product_id
 * @property string $source_id
 * @property string $item_id
 * @property string|null $to_revision_id
 * @property ItemChangeKindEnum $kind
 * @property string $stable_key
 * @property string $path
 * @property string|null $previous_path
 * @property string $title
 * @property string|null $type
 * @property string $area
 * @property TrustLevelEnum $trust_level
 * @property VisibilityEnum $visibility
 * @property ItemStatusEnum $status
 * @property string|null $superseded_by
 * @property string|null $commit
 * @property list<string>|null $changed_sections
 * @property Carbon $changed_at
 */
#[Fillable([
    'organisation_id',
    'company_id',
    'product_id',
    'source_id',
    'item_id',
    'kind',
    'stable_key',
    'path',
    'previous_path',
    'vault_version_id',
    'from_revision_id',
    'to_revision_id',
    'title',
    'type',
    'area',
    'visibility',
    'personal_data_consent_id',
    'trust_level',
    'status',
    'superseded_by',
    'commit',
    'changed_sections',
    'changed_at',
])]
class ItemChange extends Model
{
    use AppliesPerimeterScopeTrait, HasUuids;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ItemChangeKindEnum::class,
            'visibility' => VisibilityEnum::class,
            'trust_level' => TrustLevelEnum::class,
            'status' => ItemStatusEnum::class,
            'changed_sections' => 'array',
            'changed_at' => 'datetime',
        ];
    }
}
