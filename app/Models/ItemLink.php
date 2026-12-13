<?php

declare(strict_types=1);

namespace App\Models;

use App\Brain\Enums\ItemRelationEnum;
use App\Brain\Enums\ItemRelationOriginEnum;
use Database\Factories\ItemLinkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Graph edge derived from file links / wikilinks at sync time.
 *
 * @property string $id
 * @property string $from_item_id
 * @property string|null $to_item_id
 * @property string $organisation_id
 * @property string|null $company_id
 * @property string|null $product_id
 * @property string $target
 * @property string|null $raw_target
 * @property string $relation
 * @property string $origin
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'from_item_id',
    'to_item_id',
    'organisation_id',
    'company_id',
    'product_id',
    'target',
    'raw_target',
    'relation',
    'origin',
])]
class ItemLink extends Model
{
    /** @use HasFactory<ItemLinkFactory> */
    use HasFactory, HasUuids;

    protected $attributes = ['origin' => ItemRelationOriginEnum::Derived->value];

    protected static function booted(): void
    {
        static::saving(function (self $link): void {
            $relation = $link->getAttributes()['relation'] ?? null;
            $origin = $link->getAttributes()['origin'] ?? null;

            if (! is_string($relation) || ItemRelationEnum::tryFrom($relation) === null) {
                throw new InvalidArgumentException('Unsupported item link relation.');
            }

            if (! is_string($origin) || ItemRelationOriginEnum::tryFrom($origin) === null) {
                throw new InvalidArgumentException('Unsupported item link origin.');
            }
        });
    }

    /**
     * @return BelongsTo<Item, $this>
     */
    public function fromItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'from_item_id');
    }

    /**
     * @return BelongsTo<Item, $this>
     */
    public function toItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'to_item_id');
    }

    /**
     * @return BelongsTo<Organisation, $this>
     */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
