<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\SyncPermissionsAction;
use App\Database\StablePaginationScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListQueryRequest;
use App\Http\Resources\Admin\PermissionResource;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Permission;

/**
 * Read-only permissions reference (`/settings/permissions`) with the roles holding each
 * permission, plus a re-sync from PermissionEnum.
 *
 * Copied from excubia-app (no create/update/delete: permissions are enum-only).
 */
class PermissionController extends Controller
{
    public function index(ListQueryRequest $request): Response
    {
        Gate::authorize('viewAny', Permission::class);

        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return Inertia::render('settings/permissions', [
            'permissions' => PermissionResource::collection(Permission::query()
                // Only the roles the actor may see next to each permission, never another organisation's (#434).
                ->with(['roles' => fn (BelongsToMany $roles) => $roles
                    ->whereIn('roles.id', Role::query()->visibleTo($actor)->select('roles.id'))
                    ->select(['roles.id', 'roles.name'])])
                ->orderBy('name')
                ->tap(new StablePaginationScope)
                ->paginate($request->perPage())
                ->withQueryString()),
        ]);
    }

    public function sync(SyncPermissionsAction $syncPermissions): RedirectResponse
    {
        Gate::authorize('sync', Permission::class);

        $syncPermissions->execute();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Permissions synchronized.')]);

        return to_route('permissions.index');
    }
}
