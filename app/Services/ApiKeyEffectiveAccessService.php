<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\BrainGrantData;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Services\Authorization\BrainGrantService;
use InvalidArgumentException;

/** Describes the Brain operations available inside a key's live principal grant. */
final readonly class ApiKeyEffectiveAccessService
{
    public function __construct(
        private BrainRequestScopeService $perimeters,
        private BrainGrantService $grants,
        private BrainWriteGateService $writes,
    ) {}

    /**
     * @param  list<string>  $scopes
     * @return array{can: string, cannot: string}
     */
    public function preview(PerimeterData $issuer, BrainGrantData $requested, array $scopes): array
    {
        $ownerGrant = new BrainGrantData(
            $issuer->scopeId, $issuer->scopeType, $issuer->role, $issuer->maxVisibility, $issuer->areas, $issuer->pathPrefixes,
        );
        $grant = $ownerGrant->narrowForCredential($requested);

        if ($grant === null) {
            return $this->describe(false, false);
        }

        $hasRead = ApiKeyScopeEnum::grants($scopes, ApiKeyScopeEnum::BrainRead);
        $hasWrite = ApiKeyScopeEnum::grants($scopes, ApiKeyScopeEnum::BrainWrite);

        return $this->describe(
            $hasRead,
            $hasWrite && $this->writes->perimeterMayPropose($issuer)
                && $grant->role !== RoleEnum::Guest && $grant->visibility !== VisibilityEnum::Public,
            $grant->areas,
            $grant->pathPrefixes,
        );
    }

    /** @return array{can: string, cannot: string} */
    public function forKey(ApiKey $key): array
    {
        $principal = $key->principal;

        if (! $principal instanceof Principal || ! $key->hasScope(ApiKeyScopeEnum::BrainRead)) {
            return $this->describe(false, false);
        }

        try {
            $perimeter = $this->perimeters->fromApiKey($key);
        } catch (InvalidArgumentException) {
            return $this->describe(false, false);
        }

        $canRead = false;
        $canPropose = false;
        $canUseWriteScope = $this->writes->refusal($key, $perimeter) === null;

        foreach ($this->grants->covering($principal, $perimeter->scopeType, $perimeter->scopeId) as $grant) {
            if (BrainGrantData::narrowAreas($grant->areas, $perimeter->areas) === null
                || BrainGrantData::narrowPathPrefixes($grant->pathPrefixes, $perimeter->pathPrefixes) === null) {
                continue;
            }

            $canRead = true;
            $canPropose = $canPropose || ($canUseWriteScope && $grant->role !== RoleEnum::Guest
                && $grant->visibility !== VisibilityEnum::Public && $perimeter->maxVisibility !== VisibilityEnum::Public);
        }

        return $this->describe($canRead, $canPropose, $perimeter->areas, $perimeter->pathPrefixes);
    }

    /**
     * @param  list<string>  $areas
     * @param  list<string>  $paths
     * @return array{can: string, cannot: string}
     */
    private function describe(bool $canRead, bool $canPropose, array $areas = [], array $paths = []): array
    {
        if (! $canRead) {
            return ['can' => __('This key has no effective access.'), 'cannot' => __('It cannot read the brain, open proposals or change settings.')];
        }

        $can = $canPropose
            ? __('This key can read the brain, report gaps and open or edit its change proposals.')
            : __('This key can read the brain and report gaps.');
        $can .= __(' Access follows the principal’s current grant and the key’s visibility limit.');

        if ($areas !== []) {
            $can .= __(' Areas: :areas.', ['areas' => implode(', ', $areas)]);
        }

        if ($paths !== []) {
            $can .= __(' Folders: :folders.', ['folders' => implode(', ', $paths)]);
        }

        return [
            'can' => $can,
            'cannot' => $canPropose
                ? __('It cannot approve proposals, change settings or act as you.')
                : __('It cannot open or approve proposals, change settings or act as you.'),
        ];
    }
}
