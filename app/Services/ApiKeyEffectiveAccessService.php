<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Data\BrainGrantData;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use InvalidArgumentException;

/** Describes the Brain operations available through the key's request perimeter and proposal gate. */
final readonly class ApiKeyEffectiveAccessService
{
    public function __construct(
        private BrainRequestScopeService $perimeters,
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

        return $this->describe(
            ApiKeyScopeEnum::grants($scopes, ApiKeyScopeEnum::BrainRead),
            $this->writes->refusalForSelection($scopes, $grant->role) === null,
            $grant->areas,
            $grant->pathPrefixes,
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
        );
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
        $can .= __(' Access follows the key’s current perimeter and visibility limit.');
        $can .= __(' Gap reports count towards the key’s request rate limit.');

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
