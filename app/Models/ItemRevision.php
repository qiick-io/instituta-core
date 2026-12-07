<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppliesPerimeterScopeTrait;
use App\Models\Concerns\MatchesItemReferenceTrait;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * An immutable copy of an indexed item's content and its original access coordinates.
 *
 * @property string $id
 * @property string $item_id
 * @property array{item: array<string, mixed>, sections: list<array<string, mixed>>, tables: list<array<string, mixed>>, links: list<array<string, mixed>>} $metadata
 */
#[Fillable(['item_id', 'source_id', 'organisation_id', 'company_id', 'product_id', 'stable_key', 'path', 'area', 'visibility', 'type', 'resolution_key', 'trust_level', 'severity', 'revision_hash', 'metadata', 'created_at', 'personal_data_consent_id', 'status', 'effective_date'])]
class ItemRevision extends Model
{
    use AppliesPerimeterScopeTrait, HasUuids, MatchesItemReferenceTrait;

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['metadata' => 'array', 'created_at' => 'datetime'];
    }
}
