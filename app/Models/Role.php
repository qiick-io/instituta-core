<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Authorization\PermissionsTeamContextService;
use App\Traits\LogsApplicationActivityTrait;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * Spatie role with activity logging (`permission.models.role`), as in externa-core.
 *
 * @property string|null $organisation_id
 * @property bool $is_system
 * @property bool $is_assignable
 */
class Role extends SpatieRole
{
    use LogsApplicationActivityTrait;

    /**
     * The roles an actor may list or read in Settings → Roles, the role pickers and the command
     * palette (#434): every role for the instance super-admin, otherwise the global definitions
     * (no organisation) and the roles of the current organisation, never another one's.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $actor): void
    {
        $organisationId = app(PermissionsTeamContextService::class)->listedOrganisationIdFor($actor);

        if ($organisationId === null) {
            return;
        }

        if ($organisationId === '') {
            // No current organisation: the global roles only, without comparing a UUID to ''.
            $query->whereNull('organisation_id');

            return;
        }

        $query->where(fn (Builder $roles) => $roles
            ->whereNull('organisation_id')
            ->orWhere('organisation_id', $organisationId));
    }

    /**
     * Call first in the transaction that changes what roles grant. A role assignment being
     * confirmed holds the same rows, in the same order (by ID, before any permission row), so
     * the two wait for each other and never deadlock.
     *
     * @param  list<string>|null  $names  null locks every role of the guard
     */
    public static function lockDefinitions(?array $names = null, int|string|null $id = null, string $guard = 'web'): void
    {
        // The lock group and membership writers take first: a role is given to groups under it.
        if (DB::transactionLevel() > 0) {
            AccessAuthorityLockService::acquire(DB::connection(), shouldAdvance: false);
        }

        self::query()->where('guard_name', $guard)
            ->when($names !== null, fn (Builder $roles) => $roles->where(fn (Builder $named) => $named
                ->whereIn('name', $names)->when($id !== null, fn (Builder $existing) => $existing->orWhere('id', $id))))
            ->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /**
     * Whether the actor may change or delete this role's definition (#434): the instance
     * super-admin any role; an organisation admin only a role of their own organisation. A global
     * role is shared by every organisation, so only the instance super-admin changes it.
     */
    public function isManageableBy(User $actor): bool
    {
        $organisationId = app(PermissionsTeamContextService::class)->listedOrganisationIdFor($actor);

        return $organisationId === null || ($this->organisation_id !== null && $this->organisation_id === $organisationId);
    }

    /** Whether the actor may list or read this role (the same rule as visibleTo()). */
    public function isVisibleTo(User $actor): bool
    {
        $organisationId = app(PermissionsTeamContextService::class)->listedOrganisationIdFor($actor);

        return $organisationId === null || $this->organisation_id === null || $this->organisation_id === $organisationId;
    }

    protected function casts(): array
    {
        return [
            ...parent::casts(),
            'is_system' => 'boolean',
            'is_assignable' => 'boolean',
        ];
    }
}
