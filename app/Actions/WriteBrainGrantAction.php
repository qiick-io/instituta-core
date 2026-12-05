<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\BrainGrantData;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\Authorization\PerimeterShareCacheService;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Resources\WriteResourceGrantAction;

/** Writes complete brain access predicates through the package's atomic grant writer. */
final readonly class WriteBrainGrantAction
{
    public function __construct(
        private WriteResourceGrantAction $grants,
        private PerimeterShareCacheService $shareCache,
    ) {}

    public function execute(
        GrantSubjectEnum $subjectKind,
        int|string $subject,
        string $organisationId,
        BrainGrantData $grant,
        bool $isProvisioning = false,
    ): ?string {
        $definition = new ResourceGrantData(
            subjectKind: $subjectKind,
            subject: $subject,
            organisationId: $organisationId,
            resourceType: BrainResourceRegistryService::RESOURCE,
            scope: new ResourceScopeData(self::scopeKind($grant->scopeType), $grant->scopeId),
            actionKey: $grant->role->value,
            effect: GrantEffectEnum::Allow,
            constraints: $this->constraints($grant),
            bundleVersion: 1,
            expiresAt: $grant->expiresAt,
        );

        $publicId = $grant->publicId === null
            ? $this->grants->create($definition, $isProvisioning)
            : $this->grants->replace($grant->publicId, $definition, 'access-updated', $isProvisioning);

        if ($subjectKind === GrantSubjectEnum::Principal) {
            $this->shareCache->forgetVisibleScopesForPrincipal((string) $subject);
        }

        $this->shareCache->bumpReviewGeneration($grant->scopeType, $grant->scopeId);

        return $publicId;
    }

    public static function scopeKind(ScopeTypeEnum $scopeType): string
    {
        return match ($scopeType) {
            ScopeTypeEnum::Organisation => 'organisation-subtree',
            ScopeTypeEnum::Company => 'company-subtree',
            ScopeTypeEnum::Product => 'product-exact',
        };
    }

    /** @return array<string, mixed> */
    private function constraints(BrainGrantData $grant): array
    {
        $constraints = [BrainResourceRegistryService::VISIBILITY => ['version' => 1, 'operator' => 'at_most', 'level' => $grant->visibility->value]];

        if ($grant->areas !== []) {
            $constraints[BrainResourceRegistryService::AREAS] = ['version' => 1, 'mode' => 'allowlist', 'values' => $grant->areas];
        }

        if ($grant->pathPrefixes === []) {
            return $constraints;
        }

        // Each branch repeats the whole predicate, with one literal path prefix.
        return ['access.any-of' => array_map(static fn (string $prefix): array => [
            ...$constraints,
            BrainResourceRegistryService::PATH_PREFIXES => ['version' => 1, 'operator' => 'prefix', 'value' => PerimeterData::normalisePath($prefix)],
        ], $grant->pathPrefixes)];
    }
}
