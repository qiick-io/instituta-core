<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Actions\WriteBrainGrantAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Models\User;
use App\Services\Mcp\McpOAuthCredentialService;
use App\Services\PerimeterScopeColumnsService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Qiick\Access\Contracts\PerimeterActorResolverContract;
use Qiick\Access\Data\PerimeterActorData;
use Qiick\Access\Data\PerimeterRequestData;
use Qiick\Access\Data\ResourceCredentialWitnessData;
use Qiick\McpOAuth\Data\GrantBindingData;
use WeakMap;

/** Revalidates the signed-in user or verified bearer on the primary before a perimeter query. */
final class BrainPerimeterActorResolverService implements PerimeterActorResolverContract
{
    /** @var WeakMap<PerimeterRequestData, PerimeterData> */
    private WeakMap $verifiedRequests;

    private ?User $recipient = null;

    private ?ApiKey $consoleCredential = null;

    private ?GrantBindingData $consoleBinding = null;

    public function __construct()
    {
        $this->verifiedRequests = new WeakMap;
    }

    public function associate(PerimeterRequestData $request, PerimeterData $perimeter): void
    {
        $this->verifiedRequests[$request] = $perimeter;
    }

    /**
     * Evaluates a read or a policy as this person, ignoring any API key on the request.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $read
     * @return TResult
     */
    public function forRecipient(User $recipient, Closure $read): mixed
    {
        $previous = $this->recipient;
        $this->recipient = $recipient;

        try {
            return $read();
        } finally {
            $this->recipient = $previous;
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $read
     * @return TResult
     */
    public function forConsoleCredential(ApiKey $verifiedCredential, Closure $read, ?GrantBindingData $binding = null): mixed
    {
        $previous = $this->consoleCredential;
        $previousBinding = $this->consoleBinding;
        $previousRecipient = $this->recipient;
        $this->consoleCredential = $verifiedCredential;
        $this->consoleBinding = $binding;
        $this->recipient = null;

        try {
            return $read();
        } finally {
            $this->consoleCredential = $previous;
            $this->consoleBinding = $previousBinding;
            $this->recipient = $previousRecipient;
        }
    }

    public function resolve(PerimeterRequestData $request): ?PerimeterActorData
    {
        $authentication = app(Request::class);
        $credential = $this->recipient === null ? ($this->consoleCredential ?? $authentication->attributes->get('instituta.api_key')) : null;
        $perimeter = $this->verifiedRequests[$request] ?? null;

        if ($credential instanceof ApiKey) {
            if ($perimeter !== null && $perimeter->credentialId !== $credential->id) {
                return null;
            }

            $binding = $this->consoleBinding ?? $authentication->attributes->get(McpOAuthCredentialService::BINDING_ATTRIBUTE);

            return BrainAuthorizationMemoService::remember(
                ['credential', $credential->id, $credential->ceiling_version, $request, $perimeter, $binding instanceof GrantBindingData ? $binding : null],
                fn (): ?PerimeterActorData => $this->credential($request, $credential, $binding, $perimeter),
            );
        }

        if ($perimeter?->credentialId !== null) {
            return null;
        }

        $user = $this->recipient ?? Auth::user();

        if (! $user instanceof User || ! $user->is_active || $request->organisationId === null) {
            return null;
        }

        return BrainAuthorizationMemoService::remember(['person', $user->id, $request, $perimeter], static function () use ($user, $request, $perimeter): ?PerimeterActorData {
            $principals = $user->principals()->useWritePdo()->active()->where('organisation_id', $request->organisationId)->where('type', Principal::HUMAN_TYPE);
            $principal = $perimeter === null ? $principals->first() : $principals->whereKey($perimeter->principalId)->first();

            return $principal === null ? null : new PerimeterActorData($principal->id, $request->organisationId, 'web');
        });
    }

    private function credential(PerimeterRequestData $request, ApiKey $authenticated, mixed $oauthBinding, ?PerimeterData $perimeter): ?PerimeterActorData
    {
        $credential = ApiKey::query()->useWritePdo()->whereKey($authenticated->id)
            ->whereNull('revoked_at')->where('organisation_id', $request->organisationId)
            ->where('ceiling_version', $authenticated->ceiling_version)->first();

        if ($credential === null) {
            return null;
        }

        // A broader credential may act inside one product it covers. Its ceiling grants still bound the query.
        $isNarrowed = $perimeter?->scopeType === ScopeTypeEnum::Product && $credential->scope_type !== ScopeTypeEnum::Product
            && app(PerimeterScopeColumnsService::class)->coversProduct($credential->scope_type, $credential->scope_id, $perimeter->scopeId);
        $scopeType = $isNarrowed ? ScopeTypeEnum::Product : $credential->scope_type;
        $isProductWrite = $scopeType === ScopeTypeEnum::Product && $request->action === BrainResourceRegistryService::WRITE;

        if ($credential->ceiling_principal_id === null || $credential->expires_at?->isPast()
            || $request->scope->publicId !== ($isNarrowed ? $perimeter->scopeId : $credential->scope_id)
            || $request->scope->kind !== ($isProductWrite ? 'product-layer' : WriteBrainGrantAction::scopeKind($scopeType))
            || ! $credential->hasScope($request->action === BrainResourceRegistryService::WRITE ? ApiKeyScopeEnum::BrainWrite : ApiKeyScopeEnum::BrainRead)) {
            return null;
        }

        $principal = Principal::query()->useWritePdo()->whereKey($credential->owner_principal_id)->first();

        if ($principal === null || $request->action === BrainResourceRegistryService::MANAGE) {
            return null;
        }

        $witness = new ResourceCredentialWitnessData('api_keys', $credential->id, $credential->ceiling_version, idColumn: 'id');

        if ($credential->oauth_client_id !== null) {
            if (! $oauthBinding instanceof GrantBindingData || $oauthBinding->grantId !== $credential->id
                || $oauthBinding->ceilingPrincipalId !== $credential->ceiling_principal_id
                || $oauthBinding->ceilingVersion !== $credential->ceiling_version) {
                return null;
            }

            $witness = new ResourceCredentialWitnessData(GrantBindingData::TABLE, $oauthBinding->grantId, $oauthBinding->ceilingVersion, idColumn: 'grant_id');
        }

        return new PerimeterActorData(
            $principal->id,
            $request->organisationId,
            'web',
            ceilingPrincipalId: $credential->ceiling_principal_id,
            isCredential: true,
            // A self-issued credential still has a verified human owner for its ceiling.
            isDelegated: $principal->user_id !== null,
            localCredential: $witness,
        );
    }
}
