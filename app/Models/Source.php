<?php

declare(strict_types=1);

namespace App\Models;

use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\SourceAdapterEnum;
use App\Enums\SourceProviderEnum;
use App\Enums\SyncStatusEnum;
use Database\Factories\SourceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * A managed store or ingest source pinned into a tenancy scope.
 *
 * @property string $id
 * @property string $organisation_id
 * @property string|null $company_id
 * @property string|null $product_id
 * @property ScopeTypeEnum $scope_type
 * @property string $name
 * @property SourceProviderEnum $provider
 * @property string|null $remote_url
 * @property string|null $local_path
 * @property string|null $ref
 * @property int|null $sync_interval_minutes Minutes between scheduled syncs; null = only on demand or webhook.
 * @property string|null $git_credential_id Optional organisation Git credential for this remote.
 * @property string|null $webhook_secret Encrypted HMAC secret for push webhooks; null = webhook off.
 * @property string|null $path
 * @property SourceAdapterEnum $adapter
 * @property TrustLevelEnum $maximum_trust_level
 * @property TrustLevelEnum $trust_level
 * @property VisibilityEnum $default_visibility
 * @property bool $is_shared
 * @property string|null $scope_rewrite_id The pending durable index rewrite for an accepted move.
 * @property string|null $scope_rewrite_company_id
 * @property string|null $scope_rewrite_product_id
 * @property int|null $scope_rewrite_actor_id
 * @property bool $scope_rewrite_keeps_sharing
 * @property int $scope_rewrite_deferrals
 * @property string|null $scope_rewrite_failed_reason
 * @property string|null $personal_data_consent_id The current source approval, if any.
 * @property string|null $last_synced_commit
 * @property SyncStatusEnum $sync_status
 * @property Carbon|null $last_synced_at
 * @property array<string, mixed>|null $last_sync_report
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'organisation_id',
    'company_id',
    'product_id',
    'git_credential_id',
    'scope_type',
    'name',
    'provider',
    'selection_key',
    'access_mode',
    'ingest_state',
    'content_state',
    'remote_url',
    'local_path',
    'ref',
    'sync_interval_minutes',
    'webhook_secret',
    'path',
    'adapter',
    'default_visibility',
    'trust_level',
    'maximum_trust_level',
    'is_shared',
    'last_synced_commit',
    'sync_status',
    'last_synced_at',
    'last_sync_report',
])]
#[Hidden([
    'webhook_secret', 'personal_data_consent_id', 'scope_rewrite_id', 'scope_rewrite_company_id',
    'scope_rewrite_product_id', 'scope_rewrite_actor_id', 'scope_rewrite_keeps_sharing',
    'scope_rewrite_deferrals', 'scope_rewrite_failed_reason',
])]
class Source extends Model
{
    /** @use HasFactory<SourceFactory> */
    use HasFactory, HasUuids;

    public const array LOCATION_FIELDS = ['provider', 'remote_url', 'local_path', 'ref', 'path', 'adapter'];

    public const array SCOPE_FIELDS = ['scope_type', 'organisation_id', 'company_id', 'product_id'];

    public function scopeId(): string
    {
        return $this->product_id ?? $this->company_id ?? $this->organisation_id;
    }

    public const string DECLARED_TRUST_REPORT_KEY = 'declared_trust_level';

    protected $attributes = ['trust_level' => 'untrusted', 'maximum_trust_level' => 'untrusted', 'personal_data_consent_id' => null];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scope_type' => ScopeTypeEnum::class,
            'provider' => SourceProviderEnum::class,
            'adapter' => SourceAdapterEnum::class,
            'default_visibility' => VisibilityEnum::class,
            'trust_level' => TrustLevelEnum::class,
            'maximum_trust_level' => TrustLevelEnum::class,
            'is_shared' => 'boolean',
            'scope_rewrite_actor_id' => 'integer',
            'scope_rewrite_keeps_sharing' => 'boolean',
            'scope_rewrite_deferrals' => 'integer',
            'sync_status' => SyncStatusEnum::class,
            'last_synced_at' => 'datetime',
            'last_sync_report' => 'array',
            'sync_interval_minutes' => 'integer',
            'webhook_secret' => 'encrypted',
        ];
    }

    /** A successful sync records the valid declaration, if the repository provides one. */
    public function declaredTrustLevel(): ?TrustLevelEnum
    {
        $declared = $this->last_sync_report[self::DECLARED_TRUST_REPORT_KEY] ?? null;

        return is_string($declared) ? TrustLevelEnum::tryFrom($declared) : null;
    }

    /** Bind confirmation to the repository and ceiling that the operator reviewed. */
    public function trustConfigurationFingerprint(): string
    {
        return hash('sha256', serialize(Arr::only($this->getRawOriginal(), [
            'id', 'name', ...self::LOCATION_FIELDS, ...self::SCOPE_FIELDS, 'maximum_trust_level',
        ])));
    }

    /** Bind consent to both the source location and the policy state the operator reviewed. */
    public function personalDataConfigurationFingerprint(): string
    {
        return hash('sha256', serialize(Arr::only($this->getRawOriginal(), [
            'id', 'name', ...self::LOCATION_FIELDS, ...self::SCOPE_FIELDS, 'personal_data_consent_id',
        ])));
    }

    /**
     * @return BelongsTo<Organisation, $this>
     */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /**
     * @return BelongsTo<GitCredential, $this>
     */
    public function gitCredential(): BelongsTo
    {
        return $this->belongsTo(GitCredential::class, 'git_credential_id');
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
     * @return HasMany<SourceVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(SourceVersion::class);
    }

    /**
     * @return HasMany<SourceReference, $this>
     */
    public function references(): HasMany
    {
        return $this->hasMany(SourceReference::class);
    }

    /**
     * @return HasMany<Item, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(Item::class);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeShared(Builder $query): Builder
    {
        return $query->where('is_shared', true);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeSyncable(Builder $query): Builder
    {
        return $query->whereIn('provider', SourceProviderEnum::SYNCABLE);
    }
}
