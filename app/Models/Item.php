<?php

declare(strict_types=1);

namespace App\Models;

use App\Brain\Data\RejectedOptionData;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\RuleSeverityEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Concerns\AppliesPerimeterScopeTrait;
use App\Models\Concerns\MatchesItemReferenceTrait;
use Database\Factories\ItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Indexed brain document carrying denormalised scope columns for isolation.
 *
 * @property string $id
 * @property string|null $revision_id Present only on the historical read projection.
 * @property string $organisation_id
 * @property string|null $company_id
 * @property string|null $product_id
 * @property string $source_id
 * @property string $path
 * @property string $stable_key
 * @property string $type
 * @property string $area
 * @property string $title
 * @property string|null $summary
 * @property TrustLevelEnum $trust_level
 * @property RuleSeverityEnum|null $severity
 * @property array<string, list<string>>|null $applies_to
 * @property VisibilityEnum $visibility
 * @property string|null $personal_data_consent_id
 * @property string|null $commit
 * @property string $content_hash
 * @property string|null $identity_hash Keyless documents use a path-independent exact-match hash.
 * @property string|null $git_path
 * @property string|null $git_blob_sha
 * @property string|null $git_sidecar_sha
 * @property list<string>|null $git_link_keys
 * @property int $token_estimate
 * @property array<string, mixed>|null $frontmatter
 * @property ItemStatusEnum $status
 * @property string|null $superseded_by
 * @property Carbon|null $decision_date
 * @property Carbon|null $effective_date
 * @property Carbon|null $review_date
 * @property string|null $resolution_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'organisation_id',
    'company_id',
    'product_id',
    'source_id',
    'path',
    'stable_key',
    'type',
    'area',
    'title',
    'summary',
    'visibility',
    'declared_visibility',
    'personal_data_consent_id',
    'trust_level',
    'severity',
    'applies_to',
    'commit',
    'content_hash',
    'identity_hash',
    'git_path',
    'git_blob_sha',
    'git_sidecar_sha',
    'git_link_keys',
    'token_estimate',
    'frontmatter',
    'status',
    'superseded_by',
    'decision_date',
    'effective_date',
    'review_date',
    'resolution_key',
])]
class Item extends Model
{
    /** @use HasFactory<ItemFactory> */
    use AppliesPerimeterScopeTrait, HasFactory, HasUuids, MatchesItemReferenceTrait;

    /** Frontmatter key the sync writes: the declared tags of the file and those in its text. */
    public const string TAGS_KEY = 'all_tags';

    protected $attributes = ['trust_level' => 'untrusted', 'personal_data_consent_id' => null];

    /**
     * Stored frontmatter without the tags the sync derives. A decision in Git also leaves out its rejected options,
     * so that recording old options keeps the lessons that depend on it. Text without them comes back byte for byte.
     */
    public static function authoredFrontmatter(?string $frontmatter, bool $isGitDecision = false): ?string
    {
        // The sync stores frontmatter without fields as null, so nothing left after the removal is null too.
        if ($frontmatter === null || $frontmatter === '{}') {
            return null;
        }
        $fields = json_decode($frontmatter, true, flags: JSON_THROW_ON_ERROR);
        $unsigned = array_flip(self::unsignedFrontmatterKeys($isGitDecision));
        if (array_intersect_key($fields, $unsigned) === []) {
            return $frontmatter;
        }
        $fields = array_diff_key($fields, $unsigned);

        return $fields === [] ? null : json_encode($fields, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    public static function unsignedFrontmatterKeys(bool $isGitDecision): array
    {
        return $isGitDecision ? [self::TAGS_KEY, RejectedOptionData::FIELD] : [self::TAGS_KEY];
    }

    public function hasPersonalData(): bool
    {
        // Historical or partial projections can omit the marker.
        return isset($this->getAttributes()['personal_data_consent_id']);
    }

    public static function canonicalUri(string $sourceId, string $stableKey): string
    {
        return 'instituta://items/'.$sourceId.'/'.rawurlencode($stableKey);
    }

    /** @return array{source: string, path: string, section: string|null, commit: string|null, uri: string, revision_id?: string} */
    public function citation(?string $anchor = null): array
    {
        $revisionId = $this->getAttributes()['revision_id'] ?? null;
        if (! array_key_exists('revision_id', $this->getAttributes()) && $this->getRawOriginal('native_text_hash') !== null) {
            $revisionId = ItemRevision::query()->useWritePdo()->where('organisation_id', $this->organisation_id)
                ->where('source_id', $this->source_id)->where('item_id', $this->id)
                ->where('binding_generation', 0)->where('revision_generation', $this->getRawOriginal('revision_generation'))
                ->whereNull('withdrawn_at')->value('id');
        }

        return [
            'source' => $this->source_id,
            'path' => $this->path,
            'section' => $anchor,
            'commit' => $this->commit,
            'uri' => self::canonicalUri($this->source_id, $this->stable_key),
            ...(is_string($revisionId) ? ['revision_id' => $revisionId] : []),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'visibility' => VisibilityEnum::class,
            'trust_level' => TrustLevelEnum::class,
            'severity' => RuleSeverityEnum::class,
            'applies_to' => 'array',
            'token_estimate' => 'integer',
            'frontmatter' => 'array',
            'git_link_keys' => 'array',
            'status' => ItemStatusEnum::class,
            'decision_date' => 'date',
            'effective_date' => 'date',
            'review_date' => 'date',
        ];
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

    /**
     * @return BelongsTo<Source, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }

    /**
     * @return HasMany<ItemSection, $this>
     */
    public function sections(): HasMany
    {
        return $this->hasMany(ItemSection::class);
    }

    /**
     * @return HasMany<StructuredTable, $this>
     */
    public function structuredTables(): HasMany
    {
        return $this->hasMany(StructuredTable::class);
    }

    /**
     * @return HasMany<ItemLink, $this>
     */
    public function outboundLinks(): HasMany
    {
        return $this->hasMany(ItemLink::class, 'from_item_id');
    }

    /**
     * @return HasMany<ItemLink, $this>
     */
    public function inboundLinks(): HasMany
    {
        return $this->hasMany(ItemLink::class, 'to_item_id');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeVisibility(Builder $query, VisibilityEnum|string $visibility): Builder
    {
        $value = $visibility instanceof VisibilityEnum ? $visibility->value : $visibility;

        return $query->where('visibility', $value);
    }
}
