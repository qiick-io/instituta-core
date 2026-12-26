<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\AgentLessonSettingsData;
use App\Data\BrainGrantData;
use App\Data\SessionBootstrapData;
use App\Enums\AgentLessonSignalEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\Authorization\BrainGrantService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Reads the lesson switches from the primary. Each switch comes from the nearest scope that stores it:
 * product, then client, then organisation, then the built-in default, which is on.
 */
final readonly class AgentLessonSettingsService
{
    public function __construct(private BrainGrantService $grants, private PerimeterScopeColumnsService $scopeColumns) {}

    /** Limits that all products share, so only the organisation stores them. */
    public const array ORGANISATION_KEYS = [AgentLessonService::PERSON_DRAFT_LIMIT, AgentLessonService::ORGANISATION_DRAFT_LIMIT, AgentLessonService::OPEN_DRAFT_LIMIT];

    /** @return list<string> The keys that a product, a client and the organisation can each store. */
    public static function keys(): array
    {
        return [...self::switches(), AgentLessonService::DAILY_DRAFT_LIMIT];
    }

    /** @return list<string> */
    public static function switches(): array
    {
        return [
            AgentLessonService::CAPTURE_ENABLED, AgentLessonService::RECALL_ENABLED,
            ...array_map(static fn (AgentLessonSignalEnum $signal): string => $signal->settingKey(), AgentLessonSignalEnum::cases()),
        ];
    }

    public static function defaultValue(string $key): bool|int
    {
        return match ($key) {
            AgentLessonService::DAILY_DRAFT_LIMIT => AgentLessonService::DEFAULT_DAILY_DRAFT_LIMIT,
            AgentLessonService::PERSON_DRAFT_LIMIT => AgentLessonService::DEFAULT_PERSON_DRAFT_LIMIT,
            AgentLessonService::ORGANISATION_DRAFT_LIMIT => AgentLessonService::DEFAULT_ORGANISATION_DRAFT_LIMIT,
            AgentLessonService::OPEN_DRAFT_LIMIT => AgentLessonService::DEFAULT_OPEN_DRAFT_LIMIT,
            default => true,
        };
    }

    /** @return array{0: int, 1: int, 2: int} Daily person and organisation caps, and open drafts per person in a product. */
    public function sharedDraftLimits(string $organisationId): array
    {
        $resolved = $this->resolveChain([$organisationId], self::ORGANISATION_KEYS);

        return array_map(static fn (string $key): int => (int) $resolved[$key]['value'], self::ORGANISATION_KEYS);
    }

    public function forProduct(string $organisationId, string $productId): AgentLessonSettingsData
    {
        $chain = $this->productChain($organisationId, $productId);

        // A product outside the organisation never falls back to defaults that are on.
        return AgentLessonSettingsData::fromValues($chain === null
            ? array_fill_keys(self::switches(), false)
            : array_column($this->resolveChain($chain, [...self::keys(), AgentLessonService::OPEN_DRAFT_LIMIT]), 'value', 'key'));
    }

    public function isEnabled(string $organisationId, string $productId, string $key): bool
    {
        $chain = $this->productChain($organisationId, $productId);

        return $chain !== null && $this->resolveChain($chain)[$key]['value'] === true;
    }

    /**
     * The value in effect for each key, and whether the scope stores it itself.
     *
     * @return array<string, array{key: string, value: bool|int, is_inherited: bool}>
     */
    public function resolve(Organisation|Company|Product $scope): array
    {
        return $this->resolveChain($this->chain($scope), $scope instanceof Organisation ? [...self::keys(), ...self::ORGANISATION_KEYS] : self::keys());
    }

    /**
     * @param  non-empty-list<string>  $chain  Scope IDs, nearest first. The last one is the organisation.
     * @param  list<string>|null  $keys  Those of every scope unless given.
     * @return array<string, array{key: string, value: bool|int, is_inherited: bool}>
     */
    private function resolveChain(array $chain, ?array $keys = null): array
    {
        $stored = [];
        foreach ($this->stored(array_last($chain))->whereIn('scope_id', $chain)->get(['scope_id', 'key', 'value']) as $setting) {
            $stored[$setting->scope_id][$setting->key] = $setting->value;
        }

        $resolved = [];
        foreach ($keys ?? self::keys() as $key) {
            $value = self::defaultValue($key);
            foreach (in_array($key, self::ORGANISATION_KEYS, true) ? [array_last($chain)] : $chain as $scopeId) {
                if (isset($stored[$scopeId][$key])) {
                    // A stored value of the wrong type switches off instead of falling back to on.
                    $value = match (true) {
                        is_bool($value) => $stored[$scopeId][$key] === true,
                        is_int($stored[$scopeId][$key]) => $stored[$scopeId][$key],
                        default => $value,
                    };
                    break;
                }
            }
            $resolved[$key] = ['key' => $key, 'value' => $value, 'is_inherited' => ! isset($stored[$chain[0]][$key])];
        }

        return $resolved;
    }

    /** @return array<string, mixed> The values this scope stores itself. */
    public function own(Organisation|Company|Product $scope): array
    {
        return $this->stored(self::organisationId($scope))->where('scope_id', $scope->id)->pluck('value', 'key')->all();
    }

    /**
     * What the clients and products below a scope store themselves instead of following it.
     *
     * @return Collection<int, Setting>
     */
    public function overridesBelow(Organisation|Company|Product $scope): Collection
    {
        // Read first and bound as text: PostgreSQL does not compare the text column scope_id with the UUID column of a subquery.
        $products = Product::query()->useWritePdo()->whereIn('company_id', $scope instanceof Company
            ? [$scope->id]
            : Company::query()->select('id')->where('organisation_id', $scope->id))->pluck('id')->all();

        return $this->stored(self::organisationId($scope))
            ->where(static fn (Builder $below): Builder => $below
                ->where(static fn (Builder $rows): Builder => $rows->where('scope', ScopeTypeEnum::Product->value)->whereIn('scope_id', $products))
                ->when($scope instanceof Organisation, static fn (Builder $rows): Builder => $rows->orWhere('scope', ScopeTypeEnum::Company->value)))
            ->when($scope instanceof Product, static fn (Builder $rows): Builder => $rows->whereRaw('1 = 0'))
            // Clients before products, so a client's own value goes first.
            ->orderBy('scope')->orderBy('scope_id')->orderBy('key')->get();
    }

    /** The organisation, client or product with this ID. The caller authorises it. */
    public function scope(string $scopeId): Organisation|Company|Product|null
    {
        return Product::query()->useWritePdo()->find($scopeId)
            ?? Company::query()->useWritePdo()->find($scopeId)
            ?? Organisation::query()->useWritePdo()->find($scopeId);
    }

    /** Null for a scope of another organisation too, so the answer does not reveal that it exists. */
    public function scopeInOwnOrganisation(?User $person, string $scopeId): Organisation|Company|Product|null
    {
        $scope = $this->scope($scopeId);

        return $scope !== null && $person?->principals()->useWritePdo()->where('organisation_id', self::organisationId($scope))->exists() ? $scope : null;
    }

    public static function scopeType(Organisation|Company|Product $scope): ScopeTypeEnum
    {
        return match (true) {
            $scope instanceof Organisation => ScopeTypeEnum::Organisation,
            $scope instanceof Company => ScopeTypeEnum::Company,
            default => ScopeTypeEnum::Product,
        };
    }

    public static function organisationId(Organisation|Company|Product $scope): string
    {
        return match (true) {
            $scope instanceof Organisation => $scope->id,
            $scope instanceof Company => $scope->organisation_id,
            default => Company::query()->findOrFail($scope->company_id)->organisation_id,
        };
    }

    /**
     * The scopes from the header switcher whose lesson settings this person manages, as the policies decide:
     * every scope for an owner of the organisation, and otherwise the products they own, always without limits.
     *
     * @return list<array{scope_type: string, scope_id: string, label: string, role: string, kind: string|null, logo_url: string|null}>
     */
    public function manageableScopes(SessionBootstrapData $session): array
    {
        if ($session->principal === null) {
            return [];
        }

        $owned = $this->grants->availableFor($session->principal)
            ->filter(static fn (BrainGrantData $grant): bool => $grant->role === RoleEnum::Owner && $grant->areas === [] && $grant->pathPrefixes === []);
        $isOrganisationOwner = $owned->contains('scopeType', ScopeTypeEnum::Organisation);
        $productIds = $owned->where('scopeType', ScopeTypeEnum::Product)->pluck('scopeId')->all();

        return array_values(array_filter($session->scopes, static fn (array $scope): bool => $isOrganisationOwner
            || ($scope['scope_type'] === ScopeTypeEnum::Product->value && in_array($scope['scope_id'], $productIds, true))));
    }

    /**
     * The settings form of one scope, for the settings page and the drawer of a product.
     *
     * @return array<string, mixed>
     */
    public function form(Organisation|Company|Product $scope): array
    {
        $parent = match (true) {
            $scope instanceof Organisation => null,
            $scope instanceof Company => Organisation::query()->findOrFail($scope->organisation_id),
            default => Company::query()->findOrFail($scope->company_id),
        };
        $resolved = $this->resolve($scope);

        return [
            'scope' => ['type' => self::scopeType($scope)->value, 'id' => $scope->id, 'name' => $scope->name],
            'parentName' => $parent?->name,
            'settings' => AgentLessonSettingsData::fromValues(array_column($resolved, 'value', 'key'))->toArray(),
            'defaults' => $parent === null ? null : AgentLessonSettingsData::fromValues(array_column($this->resolve($parent), 'value', 'key'))->toArray(),
            'isInheriting' => $parent !== null && ! in_array(false, array_column($resolved, 'is_inherited'), true),
            'overrideCount' => $this->overridesBelow($scope)->unique('scope_id')->count(),
            'maximumDailyDrafts' => AgentLessonService::MAX_DAILY_DRAFT_LIMIT,
            'sharedLimits' => $scope instanceof Organisation ? [
                'person_draft_limit' => ['value' => $resolved[AgentLessonService::PERSON_DRAFT_LIMIT]['value'], 'maximum' => AgentLessonService::MAX_PERSON_DRAFT_LIMIT],
                'organisation_draft_limit' => ['value' => $resolved[AgentLessonService::ORGANISATION_DRAFT_LIMIT]['value'], 'maximum' => AgentLessonService::MAX_ORGANISATION_DRAFT_LIMIT],
                'open_draft_limit' => ['value' => $resolved[AgentLessonService::OPEN_DRAFT_LIMIT]['value'], 'maximum' => AgentLessonService::MAX_OPEN_DRAFT_LIMIT],
            ] : null,
        ];
    }

    /** @return non-empty-list<string>|null Null for a product outside the organisation. */
    private function productChain(string $organisationId, string $productId): ?array
    {
        [$owner, $companyId] = $this->scopeColumns->remembered(ScopeTypeEnum::Product, $productId);

        return $owner === $organisationId && $companyId !== null ? [$productId, $companyId, $owner] : null;
    }

    /** @return non-empty-list<string> Scope IDs, nearest first. UUIDs, so they cannot collide between scope types. */
    private function chain(Organisation|Company|Product $scope): array
    {
        return match (true) {
            $scope instanceof Organisation => [$scope->id],
            $scope instanceof Company => [$scope->id, $scope->organisation_id],
            default => [$scope->id, $scope->company_id, self::organisationId($scope)],
        };
    }

    /** @return Builder<Setting> A cleared setting keeps its row with a null value. */
    private function stored(string $organisationId): Builder
    {
        return Setting::query()->useWritePdo()
            ->where('organisation_id', $organisationId)->where('group', AgentLessonService::GROUP)->whereNotNull('value')
            ->whereIn('scope', [ScopeTypeEnum::Organisation->value, ScopeTypeEnum::Company->value, ScopeTypeEnum::Product->value]);
    }
}
