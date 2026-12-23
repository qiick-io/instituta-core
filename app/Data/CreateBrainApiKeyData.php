<?php

declare(strict_types=1);

namespace App\Data;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use Carbon\CarbonImmutable;

/**
 * An API key as the Keys page submits it (#201). With `agentName` the key belongs to a new
 * agent principal owned by the signed-in person; without it, to the person's own principal.
 */
readonly class CreateBrainApiKeyData
{
    /**
     * @param  list<string>  $areas  Areas the key reads (#334); empty: all the owner's.
     * @param  list<string>  $pathPrefixes  Folders the key reads (#334); empty: all the owner's.
     * @param  list<string>|null  $ipAllowlist  Addresses and CIDRs; null/empty allows every address.
     */
    public function __construct(
        public string $name,
        public ?string $agentName,
        public RoleEnum $role,
        public VisibilityEnum $maxVisibility,
        public bool $canWrite,
        public ?CarbonImmutable $expiresAt,
        public array $areas = [],
        public array $pathPrefixes = [],
        public ?array $ipAllowlist = null,
        public ?int $rateLimitPerMinute = null,
        public ?ApiKeyScopeEnum $sourcesScope = null,
        public bool $canPublish = false,
        public bool $canDelete = false,
        public ?ApiKeyScopeEnum $reviewScope = null,
        public ?ApiKeyScopeEnum $adminScope = null,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public static function fromValidated(array $validated, CarbonImmutable $expiryDeadline): self
    {
        $agentName = isset($validated['agent_name']) && is_string($validated['agent_name']) && trim($validated['agent_name']) !== ''
            ? trim($validated['agent_name'])
            : null;

        $expiresAt = self::parseExpiresAt($validated['expires_at'] ?? null);

        if ($expiresAt !== null && $expiresAt->gt($expiryDeadline)) {
            // On the last allowed calendar day, expiry is the exact MCP deadline.
            $expiresAt = $expiryDeadline;
        }

        $ipAllowlist = $validated['ip_allowlist'] ?? null;
        $ipAddresses = is_array($ipAllowlist)
            ? array_values(array_filter(array_map(strval(...), $ipAllowlist), static fn (string $entry): bool => $entry !== ''))
            : [];

        return new self(
            name: trim((string) $validated['name']),
            agentName: $validated['principal'] === 'agent' ? $agentName : null,
            role: RoleEnum::from((string) $validated['role']),
            maxVisibility: VisibilityEnum::from((string) $validated['max_visibility']),
            canWrite: (bool) ($validated['can_write'] ?? false),
            expiresAt: $expiresAt,
            areas: array_values(array_map(strval(...), is_array($validated['areas'] ?? null) ? $validated['areas'] : [])),
            pathPrefixes: isset($validated['path_prefix']) && is_string($validated['path_prefix']) && trim($validated['path_prefix']) !== ''
                ? [PerimeterData::normalisePath(trim($validated['path_prefix']))]
                : [],
            ipAllowlist: $ipAddresses === [] ? null : $ipAddresses,
            rateLimitPerMinute: isset($validated['rate_limit_per_minute']) && is_numeric($validated['rate_limit_per_minute'])
                ? (int) $validated['rate_limit_per_minute']
                : null,
            sourcesScope: match ($validated['sources_access'] ?? null) {
                'read' => ApiKeyScopeEnum::SourcesRead,
                'write' => ApiKeyScopeEnum::SourcesWrite,
                default => null,
            },
            canPublish: (bool) ($validated['can_publish'] ?? false),
            canDelete: (bool) ($validated['can_delete'] ?? false),
            reviewScope: match ($validated['review_access'] ?? null) {
                'read' => ApiKeyScopeEnum::BrainReviewRead,
                'write' => ApiKeyScopeEnum::BrainReviewWrite,
                default => null,
            },
            adminScope: match ($validated['admin_access'] ?? null) {
                'read' => ApiKeyScopeEnum::AdminRead,
                'write' => ApiKeyScopeEnum::AdminWrite,
                default => null,
            },
        );
    }

    private static function parseExpiresAt(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        // Date-only picks still expire at the end of that local calendar day.
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return CarbonImmutable::parse($value)->endOfDay();
        }

        return CarbonImmutable::parse($value)->utc();
    }
}
