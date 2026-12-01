<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Data\GlobalSearchResultData;
use App\Enums\CompanyKindEnum;
use App\Models\Company;
use App\Models\Item;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Command palette server search (#130, #430; app-ui optional pattern `command-palette`,
 * provider contract). Every group goes through the same access rules as its index page, so the
 * palette never reveals a record the user could not open: brain items inside the session
 * perimeter, the clients of the organisation the user owns (as Clients lists them), and the
 * users, groups and roles of the current organisation (`visibleTo()` on each, the scopes their
 * index pages use) behind their policies' `viewAny`; the instance super-admin sees all of them. Each group selects display columns only: never a body, section text, token or hash.
 *
 * Within a group a name that starts with the query comes first, then one with a word that starts
 * with it, then any other match (relevance()), as the palette ranks.
 */
final class GlobalSearchService
{
    /** Results per group: enough to pick from, small enough to read at a glance. */
    public const int LIMIT_PER_GROUP = 6;

    public function __construct(
        private readonly SessionPerimeterService $sessionPerimeters = new SessionPerimeterService,
        private readonly BrainClientsService $clients = new BrainClientsService,
    ) {}

    /**
     * @return array<string, list<GlobalSearchResultData>> Group type (`items`, `users`, …) => results; empty groups left out
     */
    public function search(User $user, string $query, ?PerimeterData $perimeter): array
    {
        // ponytail: `%` / `_` in the query act as LIKE wildcards (SQLite has no default escape).
        // They only widen the match inside what the user may see.
        $pattern = '%'.$query.'%';
        $groups = [
            'items' => $perimeter !== null ? $this->items($perimeter, $query, $pattern) : [],
            'clients' => $this->clientCompanies($user, $query, $pattern),
            'users' => $user->can('viewAny', User::class) ? $this->users($user, $query, $pattern) : [],
            'groups' => $user->can('viewAny', UserGroup::class) ? $this->userGroups($user, $query, $pattern) : [],
            'roles' => $user->can('viewAny', Role::class) ? $this->roles($user, $query, $pattern) : [],
        ];

        return array_filter($groups, static fn (array $results): bool => $results !== []);
    }

    /**
     * Resolve the UI session perimeter for the signed-in user (or null).
     */
    public function perimeterFor(User $user): ?PerimeterData
    {
        $principal = $this->sessionPerimeters->personPrincipal($user);

        if ($principal === null) {
            return null;
        }

        $scopes = $this->sessionPerimeters->visibleScopes($principal);

        return $this->sessionPerimeters->resolve(request(), $principal, $scopes);
    }

    /**
     * @return list<GlobalSearchResultData>
     */
    private function items(PerimeterData $perimeter, string $search, string $pattern): array
    {
        return array_values($this->relevance(Item::query(), $search, 'title')
            ->withinPerimeter($perimeter)
            ->where(static fn (Builder $query) => $query
                ->whereLike('title', $pattern)
                ->orWhereLike('stable_key', $pattern)
                ->orWhereLike('path', $pattern))
            ->orderBy('title')
            ->limit(self::LIMIT_PER_GROUP)
            ->get(['id', 'title', 'area'])
            ->map(static fn (Item $item): GlobalSearchResultData => new GlobalSearchResultData(
                id: 'item:'.$item->id,
                label: $item->title,
                description: $item->area,
                url: route('explorer.show', ['item' => $item->id], false),
            ))
            ->all());
    }

    /**
     * Client companies of the organisation the user owns, as Clients lists them; none otherwise.
     *
     * @return list<GlobalSearchResultData>
     */
    private function clientCompanies(User $user, string $search, string $pattern): array
    {
        $organisationId = $this->clients->ownerOrganisationIdFor($user);

        if ($organisationId === null) {
            return [];
        }

        return array_values($this->relevance(Company::query(), $search, 'name')
            ->where('organisation_id', $organisationId)
            ->where('kind', CompanyKindEnum::Client->value)
            ->where(static fn (Builder $query) => $query
                ->whereLike('name', $pattern)
                ->orWhereLike('slug', $pattern))
            ->orderBy('name')
            ->limit(self::LIMIT_PER_GROUP)
            ->get(['id', 'name', 'slug'])
            ->map(static fn (Company $company): GlobalSearchResultData => new GlobalSearchResultData(
                id: 'client:'.$company->id,
                label: $company->name,
                description: $company->slug,
                url: route('clients.index', ['edit' => $company->id], false),
            ))
            ->all());
    }

    /**
     * The members of the user's organisation (`User::visibleTo()`), inactive ones included, by
     * the columns Users searches: as Access → Users lists them.
     *
     * @return list<GlobalSearchResultData>
     */
    private function users(User $user, string $search, string $pattern): array
    {
        return array_values($this->relevance(User::query(), $search, 'first_name', 'last_name', 'username', 'email')
            ->visibleTo($user)
            ->where(static fn (Builder $query) => $query
                ->whereLike('first_name', $pattern)
                ->orWhereLike('last_name', $pattern)
                ->orWhereLike('username', $pattern)
                ->orWhereLike('email', $pattern))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->limit(self::LIMIT_PER_GROUP)
            ->get(['id', 'public_id', 'first_name', 'last_name', 'email'])
            ->map(static fn (User $foundUser): GlobalSearchResultData => new GlobalSearchResultData(
                id: 'user:'.$foundUser->public_id,
                label: $foundUser->name,
                description: $foundUser->email,
                url: route('users.index', ['search' => $foundUser->email, 'edit' => $foundUser->public_id], false),
            ))
            ->all());
    }

    /**
     * @return list<GlobalSearchResultData>
     */
    private function userGroups(User $user, string $search, string $pattern): array
    {
        return array_values($this->relevance(UserGroup::query(), $search, 'name')
            ->visibleTo($user)
            ->where(static fn (Builder $query) => $query
                ->whereLike('name', $pattern)
                ->orWhereLike('description', $pattern))
            ->orderBy('name')
            ->limit(self::LIMIT_PER_GROUP)
            ->get(['id', 'name', 'description'])
            ->map(static fn (UserGroup $userGroup): GlobalSearchResultData => new GlobalSearchResultData(
                id: 'group:'.$userGroup->id,
                label: $userGroup->name,
                description: $userGroup->description,
                url: route('groups.index', ['search' => $userGroup->name, 'edit' => $userGroup->id], false),
            ))
            ->all());
    }

    /**
     * The global roles and those of the user's organisation (`Role::visibleTo()`), as Settings →
     * Roles lists them.
     *
     * @return list<GlobalSearchResultData>
     */
    private function roles(User $user, string $search, string $pattern): array
    {
        return array_values($this->relevance(Role::query(), $search, 'name')
            ->visibleTo($user)
            ->whereLike('name', $pattern)
            ->orderBy('name')
            ->limit(self::LIMIT_PER_GROUP)
            ->get(['id', 'name'])
            ->map(static fn (Role $role): GlobalSearchResultData => new GlobalSearchResultData(
                id: 'role:'.$role->id,
                label: $role->name,
                description: null,
                url: route('roles.edit', $role->id, false),
            ))
            ->all());
    }

    /**
     * Orders a group by how well the query matches, before its own order: a column that starts
     * with the query, then a word in a column that starts with it, then the rest.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  literal-string  ...$columns  plain column names of the model's table
     * @return Builder<TModel>
     */
    private function relevance(Builder $query, string $search, string ...$columns): Builder
    {
        $lowerSearch = mb_strtolower($search);
        $anyColumnIsLike = '';

        foreach ($columns as $column) {
            $anyColumnIsLike .= ($anyColumnIsLike === '' ? '' : ' OR ')."LOWER({$column}) LIKE ?";
        }

        return $query->orderByRaw(
            "CASE WHEN {$anyColumnIsLike} THEN 0 WHEN {$anyColumnIsLike} THEN 1 ELSE 2 END",
            [...array_fill(0, count($columns), "{$lowerSearch}%"), ...array_fill(0, count($columns), "% {$lowerSearch}%")],
        );
    }
}
