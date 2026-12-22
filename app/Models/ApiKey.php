<?php

declare(strict_types=1);

namespace App\Models;

use App\Actions\ForgetIdempotencyKeysAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Traits\HasAreaLimitsTrait;
use App\Traits\LogsApplicationActivityTrait;
use Database\Factories\ApiKeyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Qiick\ApiKeys\TokenCodecService;
use Spatie\Activitylog\Support\LogOptions;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Bearer API key in the fleet token format `ins_{env}_{id}{secret}`.
 *
 * The plaintext appears once on create/rotate. Storage holds the public
 * `key_prefix` (`ins_{env}_{id}`) and SHA-256 of the full token. Declared
 * divergences from the shared baseline: `owner_principal_id` (keys act as Principals),
 * `scope_type` / `scope_id` (multi-tenancy), `role` / `max_visibility` (graph
 * visibility ceiling), and uuid v7 primary keys.
 *
 * @property string $id
 * @property string $name
 * @property string $key_prefix
 * @property string $key_hash
 * @property int $token_version
 * @property string $hash_algorithm
 * @property string $credential_kind
 * @property string|null $previous_key_prefix
 * @property string $owner_principal_id
 * @property string|null $organisation_id
 * @property string|null $ceiling_principal_id
 * @property int $ceiling_version
 * @property int|null $created_by
 * @property ScopeTypeEnum $scope_type
 * @property string $scope_id
 * @property RoleEnum $role
 * @property VisibilityEnum $max_visibility
 * @property list<string> $areas Narrows the grant's areas (#334); empty: the grant's.
 * @property list<string> $path_prefixes Narrows the grant's paths (#334); empty: the grant's.
 * @property list<string> $scopes
 * @property array{oauth_sensitive_scopes?: list<string>, lesson_activity_type?: string}|null $metadata
 * @property list<string>|null $ip_allowlist
 * @property int|null $rate_limit_per_minute
 * @property Carbon|null $expires_at
 * @property Carbon|null $last_used_at
 * @property Carbon|null $last_rotated_at
 * @property string|null $last_used_ip
 * @property string|null $oauth_client_id
 * @property array<string, string>|null $oauth_resource_scopes
 * @property string|null $oauth_revocation_reason
 * @property Carbon|null $revoked_at
 * @property string|null $previous_key_hash
 * @property Carbon|null $previous_key_valid_until
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'name',
    'key_prefix',
    'key_hash',
    'owner_principal_id',
    'created_by',
    'scope_type',
    'scope_id',
    'role',
    'max_visibility',
    'areas',
    'path_prefixes',
    'scopes',
    'ip_allowlist',
    'rate_limit_per_minute',
    'expires_at',
    'last_used_at',
    'last_used_ip',
    'revoked_at',
    'previous_key_hash',
    'previous_key_valid_until',
])]
#[Hidden(['key_hash', 'previous_key_hash', 'expiry_notice_claim_token'])]
class ApiKey extends Model
{
    /** @use HasFactory<ApiKeyFactory> */
    use HasAreaLimitsTrait, HasFactory, HasUuids, LogsApplicationActivityTrait;

    /** Three-letter product prefix in the fleet token format. */
    public const DEFAULT_PREFIX = 'ins';

    /** Instituta issues version 1 tokens while the database accepts explicitly tagged versions. */
    protected $attributes = [
        'token_version' => 1,
        'hash_algorithm' => TokenCodecService::DEFAULT_HASH_ALGORITHM,
    ];

    /** The first 12 bytes of an IPv4-mapped IPv6 address (`::ffff:0:0/96`). */
    private const string IPV4_MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /** Bits of the `::ffff:0:0/96` prefix: a mapped CIDR of /n, n > 96, is an IPv4 CIDR of /(n − 96). */
    private const int IPV4_MAPPED_PREFIX_BITS = 96;

    protected static function booted(): void
    {
        // A deleted key nulls api_key_id on its rows; clear the Idempotency-Key it bound first (#379).
        static::deleting(static fn (self $key) => app(ForgetIdempotencyKeysAction::class)->execute([$key->id]));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scope_type' => ScopeTypeEnum::class,
            'role' => RoleEnum::class,
            'token_version' => 'integer',
            'max_visibility' => VisibilityEnum::class,
            'scopes' => 'array',
            'metadata' => 'array',
            'oauth_resource_scopes' => 'array',
            'ip_allowlist' => 'array',
            'rate_limit_per_minute' => 'integer',
            'ceiling_version' => 'integer',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'last_rotated_at' => 'datetime',
            'revoked_at' => 'datetime',
            'previous_key_valid_until' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Principal, $this>
     */
    public function principal(): BelongsTo
    {
        return $this->belongsTo(Principal::class, 'owner_principal_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<AgentSession, $this>
     */
    public function agentSessions(): HasMany
    {
        return $this->hasMany(AgentSession::class);
    }

    /**
     * Whether the key grants a scope (write implies read on the same resource).
     */
    public function hasScope(ApiKeyScopeEnum|string $scope): bool
    {
        return ApiKeyScopeEnum::grants($this->scopes ?? [], $scope);
    }

    /**
     * Null or empty allowlist permits every address. An IPv4-mapped IPv6 address
     * (`::ffff:203.0.113.5`) is the same host as its IPv4 form on either side: IpUtils only
     * unwraps a mapped client, so a stored mapped entry is also compared in IPv4 form. The raw
     * comparison stays, so no address allowed before is refused now.
     */
    public function allowsIp(string $ipAddress): bool
    {
        $allowlist = $this->ip_allowlist;

        if ($allowlist === null || $allowlist === []) {
            return true;
        }

        $unmappedIp = self::unmappedIpv4($ipAddress);

        foreach ($allowlist as $entry) {
            if (IpUtils::checkIp($ipAddress, $entry) || IpUtils::checkIp($unmappedIp, self::unmappedIpv4Entry($entry))) {
                return true;
            }
        }

        return false;
    }

    /** The dotted IPv4 form of an IPv4-mapped IPv6 address (RFC 4291 §2.5.5.2); any other value unchanged. */
    private static function unmappedIpv4(string $address): string
    {
        $binary = @inet_pton($address);

        if ($binary === false || strlen($binary) !== 16 || ! str_starts_with($binary, self::IPV4_MAPPED_PREFIX)) {
            return $address;
        }

        return (string) inet_ntop(substr($binary, 12));
    }

    /**
     * A mapped address, or a mapped CIDR longer than /96, as IPv4. A mapped /96 or shorter stays
     * IPv6: /96 would become IPv4 /0 and admit every native IPv4 client.
     */
    private static function unmappedIpv4Entry(string $entry): string
    {
        $parts = explode('/', $entry, 2);
        $subnet = $parts[0];
        $bits = $parts[1] ?? null;
        $unmappedSubnet = self::unmappedIpv4($subnet);

        if ($unmappedSubnet === $subnet) {
            return $entry;
        }

        if ($bits === null) {
            return $unmappedSubnet;
        }

        return ctype_digit($bits) && (int) $bits > self::IPV4_MAPPED_PREFIX_BITS
            ? $unmappedSubnet.'/'.((int) $bits - self::IPV4_MAPPED_PREFIX_BITS)
            : $entry;
    }

    /**
     * Whether the presented full token matches the current or in-grace previous hash.
     */
    public function matchesToken(string $presentedToken): bool
    {
        $presentedHash = hash('sha256', $presentedToken);

        if (hash_equals($this->key_hash, $presentedHash)) {
            return true;
        }

        if (
            $this->previous_key_hash === null
            || $this->previous_key_valid_until === null
            || $this->previous_key_valid_until->isPast()
        ) {
            return false;
        }

        return hash_equals($this->previous_key_hash, $presentedHash);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->whereNull('revoked_at')
            ->where(function (Builder $builder): void {
                $builder->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            });
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeRevoked(Builder $query): Builder
    {
        return $query->whereNotNull('revoked_at');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return $this->applicationActivityLogOptions()
            ->useLogName('api-keys')
            ->logExcept(['key_hash', 'previous_key_hash']);
    }
}
