<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\BrainGrantData;
use App\Enums\ApiKeyScopeEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Services\BrainWriteGateService;
use App\Services\NativePublishingPolicyService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SessionPerimeterService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Qiick\McpOAuth\Contracts\ConsentProviderContract;
use Qiick\McpOAuth\Data\ClientInfoData;
use Qiick\McpOAuth\Data\ConsentDecisionData;
use Qiick\McpOAuth\Data\ConsentOptionData;
use Qiick\McpOAuth\Data\ConsentOptionsData;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Consent uses the current brain scope and requires an explicit approval to propose changes.
 */
final readonly class McpOAuthConsentService implements ConsentProviderContract
{
    public function __construct(
        private SessionPerimeterService $sessions,
        private PerimeterScopeColumnsService $scopeColumns,
        private BrainWriteGateService $writes,
        private McpReviewAccessService $reviews,
        private McpAdminAccessService $admin,
    ) {}

    public function options(Request $request, Authenticatable $user, ClientInfoData $client): ConsentOptionsData
    {
        $perimeter = $this->currentPerimeter($request, $user);
        $organisationId = $this->organisation($perimeter);
        $canGrant = $organisationId !== null && $perimeter !== null;
        $canWrite = $this->canWrite($perimeter);

        return new ConsentOptionsData(
            scopes: [
                new ConsentOptionData(ApiKeyScopeEnum::BrainRead->value, 'brain:read', $canGrant),
                new ConsentOptionData(ApiKeyScopeEnum::BrainWrite->value, 'brain:write', $canWrite),
                new ConsentOptionData(ApiKeyScopeEnum::BrainPublish->value, 'brain-publish:write', $canWrite && $this->canDelegate($user, $perimeter, ApiKeyScopeEnum::BrainPublish), isSensitive: true),
                new ConsentOptionData(ApiKeyScopeEnum::BrainDelete->value, 'brain-delete:write', $canWrite && $this->canDelegate($user, $perimeter, ApiKeyScopeEnum::BrainDelete), isSensitive: true),
                new ConsentOptionData(ApiKeyScopeEnum::BrainReviewRead->value, 'brain-review:read', $canGrant && $this->canReview($user, $perimeter)),
                new ConsentOptionData(ApiKeyScopeEnum::BrainReviewWrite->value, 'brain-review:write', $canGrant && $this->canReview($user, $perimeter)),
                new ConsentOptionData(ApiKeyScopeEnum::AdminRead->value, 'admin:read', $canGrant && $this->canAdminister($user, $perimeter), isSensitive: true),
                new ConsentOptionData(ApiKeyScopeEnum::AdminWrite->value, 'admin:write', $canGrant && $this->canAdminister($user, $perimeter), isSensitive: true),
            ],
            roles: [],
            resources: $canGrant ? [
                new ConsentOptionData(
                    $perimeter->scopeType->value.':'.$perimeter->scopeId,
                    $this->sessions->labelFor($perimeter),
                    true,
                    implode(' · ', [...$perimeter->areas, ...$perimeter->pathPrefixes]),
                ),
            ] : [],
            isResourceSelectionRequired: $canGrant,
            canGrant: $canGrant,
            organisations: $organisationId === null ? [] : [new ConsentOptionData($organisationId, (string) Organisation::query()->whereKey($organisationId)->value('name'), true)],
            consentVersion: $perimeter === null ? null : '1-'.substr(hash('sha256', json_encode($perimeter->toArray(), JSON_THROW_ON_ERROR)), 0, 30),
            workspaceName: $perimeter !== null && $perimeter->scopeType !== ScopeTypeEnum::Organisation ? $this->sessions->labelFor($perimeter) : null,
            effectiveAccessUrl: route('passport.authorizations.effective-access', absolute: false),
        );
    }

    public function validate(Request $request, Authenticatable $user, ConsentDecisionData $decision): void
    {
        $perimeter = $this->currentPerimeter($request, $user);
        $hasWrite = in_array(ApiKeyScopeEnum::BrainWrite->value, $decision->scopes, true);
        $mayPublish = ! in_array(ApiKeyScopeEnum::BrainPublish->value, $decision->scopes, true)
            || ($hasWrite && $this->canDelegate($user, $perimeter, ApiKeyScopeEnum::BrainPublish));
        $mayDelete = ! in_array(ApiKeyScopeEnum::BrainDelete->value, $decision->scopes, true)
            || ($hasWrite && $this->canDelegate($user, $perimeter, ApiKeyScopeEnum::BrainDelete));

        if ($perimeter === null || $decision->organisationId !== $this->organisation($perimeter)
            || $decision->hasAllResources || $decision->resources !== [$perimeter->scopeType->value.':'.$perimeter->scopeId]
            || ! ApiKeyScopeEnum::grants($decision->scopes, ApiKeyScopeEnum::BrainRead)
            // Connected apps get Brain and admin scopes only; source management needs an API key issued by an owner.
            || array_diff($decision->scopes, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value,
                ApiKeyScopeEnum::BrainPublish->value, ApiKeyScopeEnum::BrainDelete->value,
                ApiKeyScopeEnum::BrainReviewRead->value, ApiKeyScopeEnum::BrainReviewWrite->value,
                ApiKeyScopeEnum::AdminRead->value, ApiKeyScopeEnum::AdminWrite->value]) !== []
            || (ApiKeyScopeEnum::grants($decision->scopes, ApiKeyScopeEnum::BrainReviewRead) && ! $this->canReview($user, $perimeter))
            || (ApiKeyScopeEnum::grants($decision->scopes, ApiKeyScopeEnum::AdminRead) && ! $this->canAdminister($user, $perimeter))
            || ! $mayPublish || ! $mayDelete
            || ($hasWrite && ! $this->canWrite($perimeter))) {
            throw new AccessDeniedHttpException('Your current brain scope cannot authorize this connection.');
        }
    }

    private function canDelegate(Authenticatable $user, ?PerimeterData $perimeter, ApiKeyScopeEnum $ability): bool
    {
        return $user instanceof User && $perimeter !== null
            && app(NativePublishingPolicyService::class)->canDelegate($user, $perimeter->scopeType, $perimeter->scopeId, $ability);
    }

    public function currentPerimeter(Request $request, Authenticatable $user): ?PerimeterData
    {
        if (! $user instanceof User || ! $user->is_active) {
            return null;
        }

        return $this->sessions->optionalPerimeter($request);
    }

    public function organisation(?PerimeterData $perimeter): ?string
    {
        return $perimeter === null ? null : $this->scopeColumns->columnsFor($perimeter)[0];
    }

    /**
     * Preview and issuance use the same role and visibility ceiling.
     *
     * @param  list<string>  $scopes
     */
    public function credentialGrant(PerimeterData $perimeter, array $scopes): BrainGrantData
    {
        return new BrainGrantData(
            $perimeter->scopeId,
            $perimeter->scopeType,
            ApiKeyScopeEnum::grants($scopes, ApiKeyScopeEnum::BrainWrite) ? RoleEnum::Member : RoleEnum::Guest,
            $perimeter->maxVisibility === VisibilityEnum::Restricted ? VisibilityEnum::Internal : $perimeter->maxVisibility,
            $perimeter->areas,
            $perimeter->pathPrefixes,
        );
    }

    private function canReview(Authenticatable $user, ?PerimeterData $perimeter): bool
    {
        return $user instanceof User && $perimeter !== null
            && $this->reviews->canDelegate($user, $perimeter->scopeType, $perimeter->scopeId);
    }

    private function canAdminister(Authenticatable $user, ?PerimeterData $perimeter): bool
    {
        return $user instanceof User && $perimeter !== null && ! $perimeter->isLimited()
            && $this->admin->canDelegate($user, $perimeter->scopeType, $perimeter->scopeId);
    }

    private function canWrite(?PerimeterData $perimeter): bool
    {
        return $perimeter !== null && $this->writes->perimeterMayPropose($perimeter);
    }
}
