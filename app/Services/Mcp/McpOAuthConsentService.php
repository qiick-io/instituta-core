<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Data\PerimeterData;
use App\Enums\ApiKeyScopeEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Services\BrainWriteGateService;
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
    ) {}

    public function options(Request $request, Authenticatable $user, ClientInfoData $client): ConsentOptionsData
    {
        $perimeter = $this->currentPerimeter($request, $user);
        $organisationId = $this->organisation($perimeter);
        $canGrant = $organisationId !== null && $perimeter !== null;

        return new ConsentOptionsData(
            scopes: [
                new ConsentOptionData(ApiKeyScopeEnum::BrainRead->value, 'brain:read', $canGrant),
                new ConsentOptionData(ApiKeyScopeEnum::BrainWrite->value, 'brain:write', $this->canWrite($perimeter)),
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
        );
    }

    public function validate(Request $request, Authenticatable $user, ConsentDecisionData $decision): void
    {
        $perimeter = $this->currentPerimeter($request, $user);
        $hasWrite = in_array(ApiKeyScopeEnum::BrainWrite->value, $decision->scopes, true);

        if ($perimeter === null || $decision->organisationId !== $this->organisation($perimeter)
            || $decision->hasAllResources || $decision->resources !== [$perimeter->scopeType->value.':'.$perimeter->scopeId]
            || ! in_array(ApiKeyScopeEnum::BrainRead->value, $decision->scopes, true)
            // Connected apps get Brain scopes only; source management needs an API key issued by an owner.
            || array_diff($decision->scopes, [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value]) !== []
            || ($hasWrite && ! $this->canWrite($perimeter))) {
            throw new AccessDeniedHttpException('Your current brain scope cannot authorize this connection.');
        }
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

    private function canWrite(?PerimeterData $perimeter): bool
    {
        return $perimeter !== null && $this->writes->perimeterMayPropose($perimeter);
    }
}
