<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Enums\ScopeTypeEnum;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterQueryService;
use Illuminate\Support\Facades\DB;

/**
 * The brain scopes a person may give a user group access to (#258): the organisation they own
 * and its client companies. Feeds the group drawer's options and the request's validation, so a
 * group never reaches past what its editor owns.
 */
final class GroupBrainScopesService
{
    public function __construct(
        private readonly BrainClientsService $clients,
        private readonly BrainMapService $map,
    ) {}

    /**
     * The areas a group's access may be limited to (#334): those of the organisation the person owns.
     *
     * @return list<string>
     */
    public function areasFor(User $user): array
    {
        $organisationId = $this->clients->ownerOrganisationIdFor($user);

        $perimeter = $organisationId === null ? null : $this->clients->ownerPerimeter($user, $organisationId);
        if ($perimeter === null) {
            return [];
        }

        $items = Item::query()->withinPerimeter($perimeter, shouldMaterializeKeys: DB::getDriverName() === 'pgsql');

        return $this->map->areasOf($items, $organisationId);
    }

    /** @return array<string, string> The names given to those areas, by key. */
    public function areaNamesFor(User $user): array
    {
        $organisationId = $this->clients->ownerOrganisationIdFor($user);

        return $organisationId === null ? [] : app(BrainAreaService::class)->all($organisationId);
    }

    /**
     * @return list<array{value: string, label: string, organisation_id: string, scope_type: string, scope_id: string}>
     */
    public function optionsFor(User $user): array
    {
        $organisationId = $this->clients->ownerOrganisationIdFor($user);
        $perimeter = $organisationId === null ? null : $this->clients->ownerPerimeter($user, $organisationId);
        $organisation = $perimeter === null ? null : app(BrainPerimeterQueryService::class)->restrict(Organisation::query(), $perimeter)->find($organisationId);

        if ($organisation === null) {
            return [];
        }

        $options = [self::option(ScopeTypeEnum::Organisation, $organisation->id, $organisation->name, $organisation->id)];

        $clients = $this->clients->visibleClients($user, $organisation->id)
            ->orderBy('name')
            ->get(['id', 'name']);

        foreach ($clients as $client) {
            $options[] = self::option(ScopeTypeEnum::Company, $client->id, $client->name, $organisation->id);
        }

        return $options;
    }

    /**
     * The option a stored access stands for, by its `scope_type:scope_id` value.
     *
     * @return array{value: string, label: string, organisation_id: string, scope_type: string, scope_id: string}|null
     */
    public function find(User $user, string $value): ?array
    {
        foreach ($this->optionsFor($user) as $option) {
            if ($option['value'] === $value) {
                return $option;
            }
        }

        return null;
    }

    /**
     * @return array{value: string, label: string, organisation_id: string, scope_type: string, scope_id: string}
     */
    private static function option(ScopeTypeEnum $scopeType, string $scopeId, string $label, string $organisationId): array
    {
        return [
            'value' => $scopeType->value.':'.$scopeId,
            'label' => $label,
            'organisation_id' => $organisationId,
            'scope_type' => $scopeType->value,
            'scope_id' => $scopeId,
        ];
    }
}
