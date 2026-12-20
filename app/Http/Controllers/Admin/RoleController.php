<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\SaveRoleAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListQueryRequest;
use App\Http\Requests\Admin\RoleRequest;
use App\Http\Resources\Admin\RoleResource;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings pages for roles (`/settings/roles`): the list, saving and deleting.
 * Form pages live in {@see RoleFormController}.
 *
 * Copied from excubia-app.
 */
class RoleController extends Controller
{
    public function index(ListQueryRequest $request): Response
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        Gate::authorize('viewAny', Role::class);

        return Inertia::render('settings/roles', [
            'roles' => RoleResource::collection(Role::query()
                ->visibleTo($actor)
                ->withCount('permissions')
                ->orderBy('name')
                ->paginate($request->perPage())
                ->withQueryString()),
        ]);
    }

    public function store(RoleRequest $request, SaveRoleAction $saveRole): RedirectResponse
    {
        $role = new Role;
        $role->organisation_id = $request->organisationIdOfNewRole();
        $saveRole->execute($role, $request->string('name')->toString(), $request->permissions());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role created.')]);

        return to_route('roles.index');
    }

    public function update(RoleRequest $request, Role $role, SaveRoleAction $saveRole): RedirectResponse
    {
        $saveRole->execute($role, $request->string('name')->toString(), $request->permissions());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role updated.')]);

        return to_route('roles.index');
    }

    public function destroy(Role $role): RedirectResponse
    {
        Gate::authorize('delete', $role);

        // The fixed order of every access change: the writers' lock, then the role, whose deletion
        // removes the rows that give it to groups.
        DB::transaction(static function () use ($role): void {
            Role::lockDefinitions([], $role->id);
            $role->delete();
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role deleted.')]);

        return to_route('roles.index');
    }
}
