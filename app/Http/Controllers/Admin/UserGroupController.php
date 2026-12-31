<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\ChangeUserGroupsStateAction;
use App\Actions\SaveUserGroupAction;
use App\Database\StablePaginationScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListQueryRequest;
use App\Http\Requests\Admin\StoreUserGroupRequest;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserGroupRequest;
use App\Http\Resources\Admin\UserGroupResource;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\GroupBrainScopesService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin list, create, edit and soft delete for user groups and their members and roles,
 * behind `can-*-groups` (UserGroupPolicy). Create and edit happen in a drawer on the list page.
 *
 * Restore, permanent delete and bulk actions live in {@see UserGroupTrashController}.
 *
 * Copied from externa-core.
 */
class UserGroupController extends Controller
{
    /**
     * @var list<string>
     */
    private const SORTABLE_COLUMNS = ['name', 'created_at', 'updated_at'];

    /**
     * Lists groups with search, trash, sort and pagination. A JSON request returns the
     * paginated resource the group pickers read.
     */
    public function index(ListQueryRequest $request): Response|JsonResponse
    {
        Gate::authorize('viewAny', UserGroup::class);

        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $isTrashed = $request->boolean('trashed');
        $sort = $request->sortColumn(self::SORTABLE_COLUMNS, 'name');
        $direction = $request->sortDirection('asc');

        // Organisation admins only see groups of the current team; instance SA sees all.
        $query = $request->applySearch(UserGroup::query()->visibleTo($actor), ['name', 'description'])
            // A role of another organisation attached to a group stays out of its row (#434).
            ->withCount(['users', 'roles' => fn (Builder $roles) => $roles->whereIn('roles.id', Role::query()->visibleTo($actor)->select('roles.id'))])
            ->with([
                'roles' => fn (BelongsToMany $roles) => $roles->whereIn('roles.id', Role::query()->visibleTo($actor)->select('roles.id'))->select(['roles.id', 'roles.name']),
                'users:id,public_id,first_name,last_name,email',
            ]);

        if ($isTrashed) {
            $query->onlyTrashed();
        }

        $groups = $query
            ->orderBy($sort, $direction)
            ->tap(new StablePaginationScope($direction))
            ->paginate($request->perPage())
            ->withQueryString();

        if ($request->expectsJson()) {
            return UserGroupResource::collection($groups)->response($request);
        }

        return Inertia::render('admin/groups/index', [
            'groups' => UserGroupResource::collection($groups),
            'filters' => [...$request->filters($sort, $direction), 'trashed' => $isTrashed],
            'roles' => StoreUserRequest::assignableRoleOptionsFor($actor, isByRoleId: true),
            // The organisation and clients the actor may give a group brain access to (#258).
            'brainScopes' => app(GroupBrainScopesService::class)->optionsFor($actor),
            // The areas that access can be limited to (#334).
            'brainAreas' => app(GroupBrainScopesService::class)->areasFor($actor),
            'areaNames' => (object) app(GroupBrainScopesService::class)->areaNamesFor($actor),
        ]);
    }

    public function store(StoreUserGroupRequest $request, SaveUserGroupAction $saveGroup): RedirectResponse
    {
        $this->refusingTaken('name', 'user_groups', fn (): UserGroup => $saveGroup->execute(
            new UserGroup,
            $request->string('name')->toString(),
            $request->filled('description') ? $request->string('description')->toString() : null,
            $request->userIds() ?? [],
            $request->roleIds() ?? [],
            $request->brainAccess(),
        ));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('User group created.')]);

        return to_route('groups.index');
    }

    public function update(UpdateUserGroupRequest $request, UserGroup $group, SaveUserGroupAction $saveGroup): RedirectResponse
    {
        $this->refusingTaken('name', 'user_groups', fn (): UserGroup => $saveGroup->execute(
            $group,
            $request->string('name')->toString(),
            $request->filled('description') ? $request->string('description')->toString() : null,
            $request->userIds(),
            $request->roleIds(),
            $request->brainAccess(),
        ));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('User group updated.')]);

        return to_route('groups.index');
    }

    public function destroy(UserGroup $group, ChangeUserGroupsStateAction $changeGroupsState): RedirectResponse
    {
        Gate::authorize('delete', $group);

        $changeGroupsState->execute('delete', [$group->id]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('User group deleted.')]);

        return to_route('groups.index');
    }
}
