<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Role;
use Illuminate\Support\Facades\DB;

/**
 * Creates or updates a custom role and replaces its permissions. The role change is logged by
 * the model, the permissions as a `permissions_synced` activity.
 *
 * Copied from excubia-app.
 */
class SaveRoleAction
{
    /**
     * @param  list<string>  $permissions  PermissionEnum values
     */
    public function execute(Role $role, string $name, array $permissions): Role
    {
        return DB::transaction(function () use ($role, $name, $permissions): Role {
            // A role assignment being confirmed holds these rows: wait for it, or make it wait for this change.
            Role::query()->where('guard_name', 'web')
                ->where(fn ($definitions) => $definitions->where('name', $name)->when($role->exists, fn ($existing) => $existing->orWhere('id', $role->id)))
                ->lockForUpdate()->get();
            $role->name = $name;
            $role->save();
            $role->syncPermissions($permissions);
            $synced = $role->permissions()->orderBy('name')->get(['id', 'name']);

            activity()
                ->performedOn($role)
                ->event('permissions_synced')
                ->withProperties([
                    'permission_ids' => $synced->pluck('id')->values()->all(),
                    'permission_names' => $synced->pluck('name')->values()->all(),
                ])
                ->log('Role permissions synced');

            return $role;
        });
    }
}
