<?php

declare(strict_types=1);

namespace App\Models;

use App\Brain\Support\TokenEstimator;
use Database\Factories\ItemSectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Heading-anchored live section with a fingerprint of its embedding input.
 *
 * @property string $id
 * @property string $item_id
 * @property string|null $lesson_revision_id
 * @property string $organisation_id
 * @property string|null $company_id
 * @property string|null $product_id
 * @property string $anchor
 * @property string $heading
 * @property int $level
 * @property int $position
 * @property string $body
 * @property string|null $markdown
 * @property int $token_estimate
 * @property list<array<string, mixed>>|null $blocks
 * @property string $embedding_input_hash
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'item_id',
    'organisation_id',
    'company_id',
    'product_id',
    'anchor',
    'heading',
    'level',
    'position',
    'body',
    'markdown',
    'token_estimate',
    'blocks',
])]
class ItemSection extends Model
{
    /** @use HasFactory<ItemSectionFactory> */
    use HasFactory, HasUuids;

    private const string DOCUMENT_SCOPE = 'document-sections';

    protected static function booted(): void
    {
        // A lesson backing row is storage for vectors only. Ordinary readers see document sections.
        self::addGlobalScope(self::DOCUMENT_SCOPE, static fn (Builder $query) => $query->whereNull('item_sections.lesson_revision_id'));
    }

    /** @return Builder<self> */
    public static function lessonVectorRows(): Builder
    {
        return self::query()->withoutGlobalScope(self::DOCUMENT_SCOPE)->whereNotNull('item_sections.lesson_revision_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'position' => 'integer',
            'token_estimate' => 'integer',
            'blocks' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Item, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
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

    /** @return HasMany<SectionEmbedding, $this> */
    public function embeddings(): HasMany
    {
        return $this->hasMany(SectionEmbedding::class);
    }

    /** The provider input and its invalidation hash must use the same text. */
    public function embeddingText(): string
    {
        return trim($this->heading."\n\n".$this->body);
    }

    /**
     * The version marker of a section's source markdown: a proposal that edits one section
     * sends it back so materialising can tell whether that section changed meanwhile (#198).
     * Null when the section has no stored markdown (synced before #198: re-sync to get it).
     */
    public static function hashOf(?string $markdown): ?string
    {
        return $markdown === null ? null : hash('sha256', $markdown);
    }

    /**
     * The stored token estimate of a section's text (#230), see {@see TokenEstimator}.
     */
    public static function estimateTokens(?string $text): int
    {
        return TokenEstimator::forText($text);
    }
}
