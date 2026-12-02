<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\PermissionsTeamContextService;
use App\Traits\LogsApplicationActivityTrait;
use Database\Factories\UserGroupFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Qiick\Access\Groups\UserGroup as AccessUserGroup;

/**
 * Named group of users that carries attached Spatie roles: members inherit those roles (and
 * their permissions) on top of their direct roles ({@see EffectivePermissionResolverService}).
 * Organisation groups have {@see $organisation_id}; the instance super-admin group has
 * `is_instance=true` and a null organisation_id. A soft-deleted group grants nothing until
 * it is restored.
 *
 * Copied from externa-core; organisation_id / is_instance are Instituta's team hardening.
 *
 * @property int $id
 * @property string $public_id
 * @property string|null $organisation_id
 * @property bool $is_instance
 * @property string $name
 * @property string|null $description
 * @property int|null $users_count
 * @property int|null $roles_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Collection<int, Role> $roles
 */
class UserGroup extends AccessUserGroup
{
    /** @use HasFactory<UserGroupFactory> */
    use HasFactory, LogsApplicationActivityTrait;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'description',
    ];

    /**
     * The groups an actor may list, read or fill (#434): every group for the instance
     * super-admin, otherwise only the groups of the current organisation, never the instance group.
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
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where('is_instance', false)->where('organisation_id', $organisationId);
    }

    /** Whether the actor may list or read this group (the same rule as visibleTo()). */
    public function isVisibleTo(User $actor): bool
    {
        $organisationId = app(PermissionsTeamContextService::class)->listedOrganisationIdFor($actor);

        return $organisationId === null || (! $this->is_instance && $organisationId !== '' && $this->organisation_id === $organisationId);
    }

    /**
     * @return BelongsTo<Organisation, $this>
     */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        /** @var BelongsToMany<User, $this> $members */
        $members = $this->members();

        return $members;
    }

    /**
     * Resolve route binding including soft-deleted groups, so the trash can restore and
     * permanently delete them.
     *
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        return $this->withTrashed()
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->firstOrFail();
    }
}
