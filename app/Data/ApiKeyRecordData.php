<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\ApiKey;
use DateTimeImmutable;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\ApiKeys\IpAllowlistService;

/**
 * An API key row as qiick/laravel-api-keys reads it. Kept apart from the model because the
 * contract's `id()` would shadow Eloquent's `id` attribute.
 */
final readonly class ApiKeyRecordData implements ApiKeyRecordContract
{
    /** The prefix of the whole IPv4-mapped block, `::ffff:0:0/96`. */
    private const string MAPPED_BLOCK_PREFIX = '/96';

    private const int IPV4_BYTES = 4;

    public function __construct(public ApiKey $key) {}

    public function id(): string
    {
        return $this->key->id;
    }

    public function publicId(): string
    {
        return $this->key->id;
    }

    public function keyPrefix(): string
    {
        return $this->key->key_prefix;
    }

    public function keyHash(): string
    {
        return $this->key->key_hash;
    }

    public function tokenVersion(): int
    {
        return $this->key->token_version;
    }

    public function hashAlgorithm(): string
    {
        return $this->key->hash_algorithm;
    }

    public function previousKeyPrefix(): ?string
    {
        return $this->key->previous_key_prefix;
    }

    public function previousKeyHash(): ?string
    {
        return $this->key->previous_key_hash;
    }

    public function previousKeyValidUntil(): ?DateTimeImmutable
    {
        return $this->key->previous_key_valid_until?->toDateTimeImmutable();
    }

    /** An unknown stored kind reads as an OAuth grant, which the authenticator refuses. */
    public function credentialKind(): CredentialKindEnum
    {
        return CredentialKindEnum::tryFrom($this->key->credential_kind) ?? CredentialKindEnum::OauthGrant;
    }

    public function organisationId(): ?string
    {
        return $this->key->organisation_id;
    }

    public function ceilingPrincipalId(): ?string
    {
        return $this->key->ceiling_principal_id;
    }

    public function name(): string
    {
        return $this->key->name;
    }

    public function description(): ?string
    {
        return $this->key->description;
    }

    /**
     * The JSON columns go to the package as stored: the `array` cast turns a value that does not
     * decode into null, which would read as "no restriction".
     */
    public function rawScopes(): mixed
    {
        return $this->key->getRawOriginal('scopes');
    }

    /**
     * An IPv4-mapped `/96` entry would match every IPv4 client in the installed package. It is
     * handed over as `false`, which allows no address.
     */
    public function rawIpAllowlist(): mixed
    {
        $stored = $this->key->getRawOriginal('ip_allowlist');
        $entries = is_string($stored) ? json_decode($stored, true) : null;

        return is_array($entries) && array_any($entries, self::isMappedMatchAll(...)) ? false : $stored;
    }

    private static function isMappedMatchAll(mixed $entry): bool
    {
        if (! is_string($entry) || ! str_contains($entry, ':') || ! str_ends_with($entry, self::MAPPED_BLOCK_PREFIX)) {
            return false;
        }

        $address = (new IpAllowlistService)->packed(substr($entry, 0, -strlen(self::MAPPED_BLOCK_PREFIX)));

        return $address !== null && strlen($address) === self::IPV4_BYTES;
    }

    public function rawRestrictions(): mixed
    {
        return $this->key->getRawOriginal('restrictions');
    }

    public function rateLimitPerMinute(): ?int
    {
        return $this->key->rate_limit_per_minute;
    }

    public function rateLimitPerDay(): ?int
    {
        return $this->key->rate_limit_per_day;
    }

    public function rateLimitPerMonth(): ?int
    {
        return $this->key->rate_limit_per_month;
    }

    public function expiresAt(): ?DateTimeImmutable
    {
        return $this->key->expires_at?->toDateTimeImmutable();
    }

    public function expiryNotifiedAt(): ?DateTimeImmutable
    {
        return $this->key->expiry_notified_at?->toDateTimeImmutable();
    }

    public function expiryNoticeClaimedAt(): ?DateTimeImmutable
    {
        return $this->key->expiry_notice_claimed_at?->toDateTimeImmutable();
    }

    public function revokedAt(): ?DateTimeImmutable
    {
        return $this->key->revoked_at?->toDateTimeImmutable();
    }

    public function revokedByIdentifier(): ?int
    {
        return $this->key->revoked_by;
    }

    public function revocationReason(): ?ApiKeyRevocationReasonEnum
    {
        return $this->key->revocation_reason === null ? null : ApiKeyRevocationReasonEnum::tryFrom($this->key->revocation_reason);
    }

    public function exposedAt(): ?DateTimeImmutable
    {
        return $this->key->exposed_at?->toDateTimeImmutable();
    }

    public function ownerIdentifier(): string
    {
        return $this->key->owner_principal_id;
    }

    public function createdByIdentifier(): ?int
    {
        return $this->key->created_by;
    }

    public function lastUsedAt(): ?DateTimeImmutable
    {
        return $this->key->last_used_at?->toDateTimeImmutable();
    }

    public function lastUsedIp(): ?string
    {
        return $this->key->last_used_ip;
    }

    public function lastUsedUserAgent(): ?string
    {
        return $this->key->last_used_user_agent;
    }
}
