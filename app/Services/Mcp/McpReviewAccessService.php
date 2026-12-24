<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\McpReviewActorData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Models\ApiKey;
use App\Models\Item;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\PerimeterScopeColumnsService;
use Closure;

/**
 * Authorises the MCP review tools (#753): the credential's own scope, intersected with the current
 * owner access of the person who created it. A record is visible only when both can read it.
 */
final readonly class McpReviewAccessService
{
    public function __construct(
        private McpActingCredentialService $credentials,
        private BrainPerimeterActorResolverService $resolver,
        private BrainPerimeterQueryService $perimeters,
        private PerimeterScopeColumnsService $scopeColumns,
    ) {}

    /** Whether this person owns the scope now, so may give a credential the review scopes. */
    public function canDelegate(?User $creator, ScopeTypeEnum $scopeType, string $scopeId): bool
    {
        return $creator !== null && $creator->is_active
            && $this->credentials->perimeterOf($creator, $this->scopeColumns->forScope($scopeType, $scopeId)[0], $scopeType, $scopeId)?->role === RoleEnum::Owner;
    }

    /**
     * Resolves the credential and its creator for one call. Nothing is cached between calls.
     *
     * @throws ContractException
     */
    public function actor(ApiKey $key, PerimeterData $keyPerimeter, ApiKeyScopeEnum $scope): McpReviewActorData
    {
        if (! $key->hasScope($scope)) {
            throw new ContractException(ContractErrorCodeEnum::AbilityMissing, 'Ability '.$scope->value.' is required.');
        }

        $person = $this->credentials->creator($key);
        $personPerimeter = $person === null ? null
            : $this->credentials->perimeterOf($person, $key->organisation_id, $keyPerimeter->scopeType, $keyPerimeter->scopeId);

        if ($person === null || $personPerimeter?->role !== RoleEnum::Owner) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'The person who created this key must be an owner of this scope.');
        }

        return new McpReviewActorData($key, $keyPerimeter, $person, $personPerimeter);
    }

    /**
     * Runs a perimeter read as the credential's creator, with their own grants.
     *
     * @template TResult
     *
     * @param  Closure(PerimeterData): TResult  $read
     * @return TResult
     */
    public function asPerson(McpReviewActorData $actor, Closure $read): mixed
    {
        return $this->resolver->forRecipient($actor->person, static fn (): mixed => $read($actor->personPerimeter));
    }

    /**
     * The items among these IDs that the credential and its creator may both use for this action.
     *
     * @param  list<string>  $itemIds
     * @return list<string>
     */
    public function visibleItemIds(McpReviewActorData $actor, array $itemIds, string $action = BrainResourceRegistryService::READ): array
    {
        return $this->visibleIds($actor, $itemIds, fn (PerimeterData $perimeter, array $ids): array => array_values(
            $this->perimeters->restrict(Item::query(), $perimeter, $action)->whereKey($ids)->get(['id'])->map(static fn (Item $item): string => $item->id)->all(),
        ));
    }

    /**
     * @param  list<string>  $proposalIds
     * @return list<string>
     */
    public function visibleProposalIds(McpReviewActorData $actor, array $proposalIds): array
    {
        return $this->visibleIds($actor, $proposalIds, static fn (PerimeterData $perimeter, array $ids): array => array_values(
            Proposal::query()->reviewableIn($perimeter, $ids)->get(['id'])->map(static fn (Proposal $proposal): string => $proposal->id)->all(),
        ));
    }

    /**
     * The review entries among these IDs that both may read completely. One hidden document hides
     * its whole batch, whatever the status, because a batch is described and decided as one.
     *
     * @param  list<string>  $entryIds
     * @return list<string> In the given order.
     */
    public function visibleEntryIds(McpReviewActorData $actor, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        $entries = Proposal::query()->useWritePdo()->whereKey($entryIds)->get(['id', 'batch_id'])->toBase();
        // Two indexed reads: one with an OR would scan the scope.
        $batchIds = $entries->pluck('batch_id')->filter()->values()->all();
        $documents = $batchIds === [] ? $entries
            : $entries->concat(Proposal::query()->useWritePdo()->whereIn('batch_id', $batchIds)->get(['id', 'batch_id']))->unique('id');
        $visible = array_flip($this->visibleProposalIds($actor, array_values($documents->map(static fn (Proposal $document): string => $document->id)->all())));
        $hidden = $documents->reject(static fn (Proposal $document): bool => isset($visible[$document->id]))
            ->map(static fn (Proposal $document): string => $document->batch_id ?? $document->id)->all();

        return array_values(array_filter($entryIds, static fn (string $id): bool => isset($visible[$id]) && ! in_array($id, $hidden, true)));
    }

    /**
     * @param  list<string>  $ids
     * @param  Closure(PerimeterData, list<string>): list<string>  $read
     * @return list<string>
     */
    private function visibleIds(McpReviewActorData $actor, array $ids, Closure $read): array
    {
        $keyVisible = $ids === [] ? [] : $read($actor->keyPerimeter, $ids);

        return $keyVisible === [] ? [] : $this->asPerson($actor, static fn (PerimeterData $perimeter): array => $read($perimeter, $keyVisible));
    }
}
