<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\BrainGrantData;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use App\Services\Mcp\McpActingCredentialService;
use App\Services\Mcp\McpAdminAccessService;
use App\Services\Mcp\McpReviewAccessService;
use InvalidArgumentException;

/** Describes the Brain operations available through the key's request perimeter and proposal gate. */
final readonly class ApiKeyEffectiveAccessService
{
    public function __construct(
        private BrainRequestScopeService $perimeters,
        private BrainWriteGateService $writes,
        private McpReviewAccessService $reviews,
        private McpActingCredentialService $credentials,
        private McpAdminAccessService $admin,
    ) {}

    /**
     * @param  list<string>  $scopes
     * @return array{can: string, cannot: string}
     */
    public function preview(PerimeterData $issuer, BrainGrantData $requested, array $scopes, bool $isOAuthClient = false): array
    {
        $ownerGrant = new BrainGrantData(
            $issuer->scopeId, $issuer->scopeType, $issuer->role, $issuer->maxVisibility, $issuer->areas, $issuer->pathPrefixes,
        );
        $grant = $ownerGrant->narrowForCredential($requested);

        if ($grant === null) {
            return $this->describe(false, false, isOAuthClient: $isOAuthClient);
        }

        return $this->describe(
            ApiKeyScopeEnum::grants($scopes, ApiKeyScopeEnum::BrainRead),
            $this->writes->refusalForSelection($scopes, $grant->role) === null,
            $grant->areas,
            $grant->pathPrefixes,
            $this->sourcesAccess($scopes, $grant->role),
            isOAuthClient: $isOAuthClient,
            review: $issuer->role === RoleEnum::Owner ? $this->reviewAccess($scopes) : 'none',
            admin: $issuer->role === RoleEnum::Owner && $issuer->scopeType === ScopeTypeEnum::Organisation
                && $grant->areas === [] && $grant->pathPrefixes === [] ? $this->adminAccess($scopes) : 'none',
        );
    }

    /** @return array{can: string, cannot: string} */
    public function forKey(ApiKey $key): array
    {
        if (! $key->hasScope(ApiKeyScopeEnum::BrainRead)) {
            return $this->describe(false, false);
        }

        try {
            $perimeter = $this->perimeters->fromApiKey($key);
        } catch (InvalidArgumentException) {
            return $this->describe(false, false);
        }

        return $this->describe(
            true,
            $this->writes->refusal($key, $perimeter) === null,
            $perimeter->areas,
            $perimeter->pathPrefixes,
            $this->sourcesAccess($key->scopes ?? [], $perimeter->role),
            review: $this->reviews->canDelegate($this->credentials->creator($key), $perimeter->scopeType, $perimeter->scopeId)
                ? $this->reviewAccess($key->scopes ?? []) : 'none',
            admin: ! $perimeter->isLimited() && $this->admin->canDelegate($this->credentials->creator($key), $perimeter->scopeType, $perimeter->scopeId)
                ? $this->adminAccess($key->scopes ?? []) : 'none',
        );
    }

    /**
     * Source management follows the sources scope; writing it also needs an owner key.
     *
     * @param  list<string>  $scopes
     * @return 'none'|'read'|'write'
     */
    private function sourcesAccess(array $scopes, RoleEnum $role): string
    {
        return match (true) {
            ApiKeyScopeEnum::grants($scopes, ApiKeyScopeEnum::SourcesWrite) && $role === RoleEnum::Owner => 'write',
            ApiKeyScopeEnum::grants($scopes, ApiKeyScopeEnum::SourcesRead) => 'read',
            default => 'none',
        };
    }

    /**
     * @param  list<string>  $scopes
     * @return 'none'|'read'|'write'
     */
    private function reviewAccess(array $scopes): string
    {
        return match (true) {
            ApiKeyScopeEnum::grants($scopes, ApiKeyScopeEnum::BrainReviewWrite) => 'write',
            ApiKeyScopeEnum::grants($scopes, ApiKeyScopeEnum::BrainReviewRead) => 'read',
            default => 'none',
        };
    }

    /**
     * @param  list<string>  $scopes
     * @return 'none'|'read'|'write'
     */
    private function adminAccess(array $scopes): string
    {
        return match (true) {
            ApiKeyScopeEnum::grants($scopes, ApiKeyScopeEnum::AdminWrite) => 'write',
            ApiKeyScopeEnum::grants($scopes, ApiKeyScopeEnum::AdminRead) => 'read',
            default => 'none',
        };
    }

    /**
     * @param  list<string>  $areas
     * @param  list<string>  $paths
     * @return array{can: string, cannot: string}
     */
    private function describe(bool $canRead, bool $canPropose, array $areas = [], array $paths = [], string $sources = 'none', bool $isOAuthClient = false, string $review = 'none', string $admin = 'none'): array
    {
        if (! $canRead) {
            return [
                'can' => $isOAuthClient ? __('This client has no effective access.') : __('This key has no effective access.'),
                'cannot' => __('It cannot read the brain, open proposals or change settings.'),
            ];
        }

        $can = match (true) {
            $canPropose && $isOAuthClient => __('This client can read the brain, report gaps and open or edit its change proposals.'),
            $isOAuthClient => __('This client can read the brain and report gaps.'),
            $canPropose => __('This key can read the brain, report gaps and open or edit its change proposals.'),
            default => __('This key can read the brain and report gaps.'),
        };
        if ($canPropose) {
            $can .= __(' Native changes can publish immediately in a Direct scope.');
        }
        $can .= $isOAuthClient
            ? __(' Access follows the client’s current perimeter and visibility limit.')
            : __(' Access follows the key’s current perimeter and visibility limit.').__(' Gap reports count towards the key’s request rate limit.');
        $can .= match ($sources) {
            'write' => __(' It can list sources and connections, change their schedule and default visibility and start syncs, as far as your own current permissions allow. Adding sources, trust increases and personal data wait for a person in Instituta.'),
            'read' => __(' It can list sources with their sync status.'),
            default => '',
        };

        $can .= match ($review) {
            'write' => __(' It can list gaps and open proposals with their changed text, save cited drafts and prepare review decisions. A person confirms every decision.'),
            'read' => __(' It can list gaps and open proposals with their changed text.'),
            default => '',
        };

        if ($admin !== 'none') {
            $can .= __(' It can read the organisation’s clients, products, members, settings, health and activity log, as far as your own current permissions allow.');
        }
        if ($admin === 'write') {
            $can .= __(' It can also create and rename clients, products and areas, change some settings and extend activity log retention. It can prepare invitations, role and permission changes and shorter retention, which only you can confirm.');
        }

        if ($areas !== []) {
            $can .= __(' Areas: :areas.', ['areas' => implode(', ', $areas)]);
        }

        if ($paths !== []) {
            $can .= __(' Folders: :folders.', ['folders' => implode(', ', $paths)]);
        }

        return [
            'can' => $can,
            'cannot' => ($canPropose
                ? __('It cannot approve proposals, change settings or act as you.')
                : __('It cannot open or approve proposals, change settings or act as you.'))
                .($sources === 'none' ? '' : __(' It never handles connection secrets.')),
        ];
    }
}
