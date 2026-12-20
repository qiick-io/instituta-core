<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\GitCredentialKindEnum;
use App\Services\ConnectorEncryptionService;
use App\Traits\LogsApplicationActivityTrait;
use Carbon\CarbonInterface;
use Database\Factories\GitCredentialFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use SensitiveParameter;
use Spatie\Activitylog\Support\LogOptions;

/**
 * The manual Git projection of source connections, used by the existing credential workflow.
 *
 * @property string $id
 * @property string $organisation_id
 * @property string $name
 * @property string $host
 * @property GitCredentialKindEnum $kind
 * @property string|null $username
 * @property string|null $secret
 * @property string $secret_hint
 * @property bool $is_read_only
 * @property CarbonInterface $expires_at
 * @property CarbonInterface|null $last_used_at
 * @property int|null $created_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
#[Fillable([
    'id',
    'organisation_id',
    'name',
    'host',
    'kind',
    'username',
    'secret',
    'secret_hint',
    'is_read_only',
    'expires_at',
    'last_used_at',
    'created_by',
])]
#[Hidden([
    'secret', 'username', 'secret_hint', 'account_id_ciphertext', 'auth_options_ciphertext',
    'access_token_ciphertext', 'refresh_token_ciphertext', 'revocation_ciphertext',
])]
class GitCredential extends Model
{
    /** @use HasFactory<GitCredentialFactory> */
    use HasFactory, HasUuids, LogsApplicationActivityTrait;

    protected $table = 'source_connections';

    protected $attributes = [
        'provider' => 'git',
        'usage' => 'organisation',
        'state' => 'active',
        'granted_scopes' => '[]',
        'is_read_only' => false,
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('manual-git', fn (Builder $query) => $query
            ->where('source_connections.provider', 'git')
            ->where('source_connections.usage', 'organisation')
            ->whereNull(['source_connections.company_id', 'source_connections.product_id', 'source_connections.owner_principal_id', 'source_connections.provider_app_id'])
            ->whereIn('source_connections.auth_kind', GitCredentialKindEnum::values()));

        static::creating(function (self $credential): void {
            $credential->forceFill([
                'resource_key' => hash('sha256', ''),
                'account_key' => hash('sha256', $credential->id),
            ]);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'auth_kind' => GitCredentialKindEnum::class,
            'is_read_only' => 'boolean',
            'access_expires_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    /** @return Attribute<string, string> */
    protected function host(): Attribute
    {
        return Attribute::make(
            get: fn (): string => (string) $this->getAttribute('authority'),
            set: fn (string $host): array => ['authority' => $host, 'authority_key' => hash('sha256', $host)],
        );
    }

    /** @return Attribute<GitCredentialKindEnum, GitCredentialKindEnum> */
    protected function kind(): Attribute
    {
        return Attribute::make(
            get: fn (): GitCredentialKindEnum => GitCredentialKindEnum::from((string) $this->attributes['auth_kind']),
            set: fn (GitCredentialKindEnum $kind): array => ['auth_kind' => $kind->value],
        );
    }

    /** @return Attribute<CarbonInterface, CarbonInterface> */
    protected function expiresAt(): Attribute
    {
        return Attribute::make(
            get: fn (): CarbonInterface => $this->asDateTime($this->attributes['access_expires_at']),
            set: fn (CarbonInterface $expiry): array => ['access_expires_at' => $this->fromDateTime($expiry)],
        );
    }

    /** @return Attribute<string|null, string|null> */
    protected function username(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->readSlot('auth_options_ciphertext'),
            set: fn (?string $value): array => $this->writeSlot('auth_options_ciphertext', $value),
        );
    }

    /** @return Attribute<string|null, string|null> */
    protected function secret(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->readSlot('access_token_ciphertext'),
            set: fn (?string $value): array => $this->writeSlot('access_token_ciphertext', $value),
        );
    }

    private function readSlot(string $field): ?string
    {
        return isset($this->attributes[$field])
            ? app(ConnectorEncryptionService::class)->open($this->organisation_id, $this->getTable(), $this->id, $field, $this->host, (string) $this->attributes[$field])
            : null;
    }

    /** @return array<string, string|null> */
    private function writeSlot(string $field, #[SensitiveParameter] ?string $value): array
    {
        return [$field => $value === null ? null
            : app(ConnectorEncryptionService::class)->seal($this->organisation_id, $this->getTable(), $this->id, $field, $this->host, $value)];
    }

    /**
     * @return BelongsTo<Organisation, $this>
     */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<Source, $this>
     */
    public function sources(): HasMany
    {
        return $this->hasMany(Source::class, 'connection_id');
    }

    public function isExpired(?CarbonInterface $moment = null): bool
    {
        return $this->expires_at->lte($moment ?? now());
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query, ?CarbonInterface $moment = null): Builder
    {
        return $query->where('state', 'active')->where('access_expires_at', '>', $moment ?? now());
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWhereHost(Builder $query, string $host): Builder
    {
        return $query->where('authority_key', hash('sha256', $host))->where('authority', $host);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('git-credentials')
            ->logOnly(['organisation_id', 'name', 'authority', 'auth_kind', 'is_read_only', 'access_expires_at'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
