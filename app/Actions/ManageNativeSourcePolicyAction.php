<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\McpSourceActorData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\SourcePolicyRequest;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService as Resource;
use App\Services\BrainRequestScopeService;
use App\Services\CredentialLockService;
use App\Services\Mcp\McpSourceManagementService;
use App\Services\NativePublishingPolicyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Qiick\Access\SuperAdminMutex;

/** Source policy changes from credentials are requests, even when they lower trust. */
final readonly class ManageNativeSourcePolicyAction
{
    public const array FIELDS = ['trust' => 'trust_level', 'visibility' => 'default_visibility', 'sharing' => 'is_shared'];

    public function __construct(
        private NativePublishingPolicyService $publishing,
        private BrainPerimeterQueryService $perimeters,
        private BrainPerimeterActorResolverService $actors,
        private ActivityEventLoggerService $audit,
    ) {}

    /** @param array<string,mixed> $input
     * @return list<string>
     */
    public function request(McpSourceActorData $actor, Source $source, array $input): array
    {
        $pending = [];
        foreach (self::FIELDS as $kind => $field) {
            $value = $input[$field] ?? null;
            if ($value === null) {
                continue;
            }

            if (! $this->mayChange($actor->person, $actor->personPerimeter, $source, $kind)
                || ($kind === 'visibility' && ! app(McpSourceManagementService::class)
                    ->mayGrantVisibility($actor, VisibilityEnum::from($value)))
                || ($kind === 'sharing' && $source->scope_type !== ScopeTypeEnum::Company)) {
                throw new ContractException(ContractErrorCodeEnum::Forbidden, 'The key creator cannot request this source policy change.');
            }

            SourcePolicyRequest::invalidate($source, $kind);
            $request = new SourcePolicyRequest;
            $request->forceFill([
                'organisation_id' => $source->organisation_id,
                'source_id' => $source->id,
                'kind' => $kind,
                $field => $value,
                'requested_by_principal_id' => $actor->personPerimeter->principalId,
                'api_key_id' => $actor->key->id,
                'configuration_fingerprint' => SourcePolicyRequest::fingerprintFor($source, $kind),
            ])->save();
            $this->audit->log('brain', 'source.policy_requested', 'source.policy_requested', $source, $actor->person, [
                'kind' => $kind, 'policy_request_id' => $request->id, 'api_key_id' => $actor->key->id,
            ]);
            $pending[] = $kind;
        }

        return $pending;
    }

    public function decide(User $reviewer, PerimeterData $perimeter, string $scopeId, string $requestId, bool $isAccepted, ?string $sourceName): void
    {
        abort_unless(auth('web')->id() === $reviewer->id && request()->bearerToken() === null && $scopeId === $perimeter->scopeId, 403);
        $connection = DB::connection();
        SuperAdminMutex::assertCommittedIsolation($connection);
        $connection->transaction(function () use ($connection, $reviewer, $perimeter, $requestId, $isAccepted, $sourceName): void {
            SuperAdminMutex::acquire($connection);
            $source = $this->publishing->sourceForSettings($perimeter);
            $proposal = $source === null ? null : SourcePolicyRequest::query()->where('source_id', $source->id)
                ->where('organisation_id', $source->organisation_id)->find($requestId);
            abort_if($source === null || $proposal === null || ! $this->mayChange($reviewer, $perimeter, $source, $proposal->kind), 404);
            $key = $proposal->apiKey()->useWritePdo()->first();
            $locks = app(CredentialLockService::class);
            $locked = $key === null ? null : $locks->lock($locks->ownerChain($key->owner_principal_id), [$key->id]);
            $key = ($locked['keys'] ?? null)?->get($key->id ?? '');
            Organisation::query()->lockForUpdate()->findOrFail($source->organisation_id);
            $source = Source::query()->lockForUpdate()->findOrFail($source->id);
            $proposal = SourcePolicyRequest::query()->where('source_id', $source->id)->lockForUpdate()->find($requestId);
            if ($proposal === null || ! $this->mayChange($reviewer, $perimeter, $source, $proposal->kind)
                || ! $this->perimeters->allowsUnrestrictedScope($perimeter, Resource::REVIEW)
                || ! hash_equals(SourcePolicyRequest::fingerprintFor($source, $proposal->kind), $proposal->configuration_fingerprint)
                || ($this->publishing->rule($source)['fourEyes'] && $perimeter->principalId === $proposal->getRawOriginal('requested_by_principal_id'))) {
                throw $this->stale();
            }
            if ($isAccepted) {
                $principalId = $proposal->getRawOriginal('requested_by_principal_id');
                $sources = app(McpSourceManagementService::class);
                if ($key === null || $locked === null || ! $locks->isChainActive($key->owner_principal_id, $locked['principals'])
                    || ! $sources->requesterStillAuthorised($key, $source)) {
                    throw $this->stale();
                }

                $author = $sources->actor($key, app(BrainRequestScopeService::class)->fromApiKey($key), ApiKeyScopeEnum::SourcesWrite);
                $visibility = VisibilityEnum::tryFromLoose($proposal->getRawOriginal('default_visibility'));
                if ($author->personPerimeter->principalId !== $principalId || ! $this->mayChange($author->person, $author->personPerimeter, $source, $proposal->kind)
                    || ($proposal->kind === 'visibility' && ($visibility === null || ! $sources->mayGrantVisibility($author, $visibility)))) {
                    throw $this->stale();
                }

                $this->apply($source, $proposal, $sourceName);
            }

            $proposal->delete();
            $this->audit->log('brain', $isAccepted ? 'source.policy_applied' : 'source.policy_rejected', 'source.policy_decided', $source, $reviewer, [
                'kind' => $proposal->kind, 'policy_request_id' => $proposal->id,
            ]);
        });
    }

    public function mayChange(User $person, PerimeterData $perimeter, Source $source, string $kind): bool
    {
        if (! $person->is_active || ! $perimeter->canReadPersonalData() || $perimeter->scopeType !== $source->scope_type
            || $perimeter->scopeId !== $source->scopeId() || $source->getRawOriginal('ingest_state') !== 'active'
            || $source->getRawOriginal('content_state') !== 'visible') {
            return false;
        }

        return $this->actors->forRecipient($person, fn (): bool => match ($kind) {
            'trust' => Gate::forUser($person)->allows('manageTrustInPerimeter', [Source::class, $perimeter])
                && $this->perimeters->allowsUnrestrictedScope($perimeter, Resource::MANAGE),
            'visibility' => $this->perimeters->allowsUnrestrictedScope($perimeter, Resource::MANAGE_VISIBILITY),
            'sharing' => $this->perimeters->allowsUnrestrictedScope($perimeter, Resource::MANAGE_SHARING),
            default => false,
        });
    }

    private function apply(Source $source, SourcePolicyRequest $proposal, ?string $sourceName): void
    {
        if ($proposal->kind === 'trust' && $proposal->trust_level !== null) {
            if ($proposal->trust_level === TrustLevelEnum::Authoritative && $sourceName !== $source->name) {
                throw ValidationException::withMessages(['source_name_confirmation' => __('Type the exact repository name to confirm.')]);
            }
            $source->forceFill(['maximum_trust_level' => $proposal->trust_level, 'trust_level' => $proposal->trust_level])->save();
        }

        if ($proposal->kind === 'visibility') {
            $visibility = VisibilityEnum::tryFromLoose($proposal->getRawOriginal('default_visibility')) ?? throw $this->stale();
            $source->forceFill(['default_visibility' => $visibility])->save();
            // Tightening also fences old pins. A looser default only applies to new notes.
            $lessRestrictive = match ($visibility) {
                VisibilityEnum::Public => [],
                VisibilityEnum::Internal => [VisibilityEnum::Public->value],
                VisibilityEnum::Restricted => [VisibilityEnum::Public->value, VisibilityEnum::Internal->value],
            };
            foreach (['items', 'item_revisions', 'item_changes', 'item_aliases'] as $table) {
                DB::table($table)->where('organisation_id', $source->organisation_id)->where('source_id', $source->id)
                    ->whereIn('visibility', $lessRestrictive)->update(['visibility' => $visibility->value]);
            }
        }

        if ($proposal->kind === 'sharing' && $source->scope_type === ScopeTypeEnum::Company) {
            $isShared = (bool) $proposal->getRawOriginal('is_shared');
            if ($isShared && ! $source->is_shared) {
                app(ResetLegacySourceSharingAction::class)->execute();
            }
            $source->forceFill(['is_shared' => $isShared])->save();
        }
    }

    private function stale(): ValidationException
    {
        return ValidationException::withMessages(['policy_request_id' => __('This request was replaced, already answered or is no longer valid. Review the source again.')]);
    }
}
