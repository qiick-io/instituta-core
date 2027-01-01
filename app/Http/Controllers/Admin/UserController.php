<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\CreateUserAction;
use App\Actions\DeleteUserAction;
use App\Actions\UpdateUserAction;
use App\Database\StablePaginationScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListQueryRequest;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Http\Resources\Admin\UserResource;
use App\Models\User;
use App\Services\SessionPerimeterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin pages for dashboard users, behind `can-*-users` (UserPolicy). Create and edit happen
 * in a drawer on the list page.
 *
 * Copied from excubia-app (adapted to Admin namespace); user groups as in externa-core.
 */
class UserController extends Controller
{
    /**
     * @var list<string>
     */
    private const SORTABLE_COLUMNS = ['name', 'email', 'is_active', 'created_at', 'updated_at'];

    /**
     * Lists users with search, sort and pagination.
     */
    public function index(ListQueryRequest $request): Response|JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        Gate::authorize('viewAny', User::class);

        $sort = $request->sortColumn(self::SORTABLE_COLUMNS, 'created_at');
        $direction = $request->sortDirection('desc');
        $users = fn (): AnonymousResourceCollection => $this->userPage($request, $actor, $sort, $direction);

        if ($request->expectsJson()) {
            return $users()->response($request);
        }

        return Inertia::render('admin/users/index', [
            'users' => $users,
            'filters' => $request->filters($sort, $direction),
            'roles' => fn (): array => StoreUserRequest::assignableRoleOptionsFor($actor),
        ]);
    }

    /** @param  'asc'|'desc'  $direction */
    private function userPage(ListQueryRequest $request, User $actor, string $sort, string $direction): AnonymousResourceCollection
    {
        $query = $request->applySearch(User::query()->visibleTo($actor), ['first_name', 'last_name', 'username', 'email']);
        // Whole group rows: the policy behind `can_update` reads them for the target's roles.
        $query->with(['roles:id,name', 'groups']);

        if ($sort === 'name') {
            $query->orderBy('first_name', $direction)->orderBy('last_name', $direction);
        } else {
            $query->orderBy($sort, $direction);
        }

        return UserResource::collection($query
            ->tap(new StablePaginationScope($direction))
            ->paginate($request->perPage())
            ->withQueryString());
    }

    /**
     * The roles the user may grant, as the paginator JSON the registry picker reads.
     */
    public function assignableRoles(ListQueryRequest $request): JsonResponse
    {
        abort_unless(Gate::allows('create', User::class) || Gate::allows('viewAny', User::class), 403);

        $actor = $request->user();
        $search = mb_strtolower(trim($request->string('search')->toString()));
        $roles = array_values(array_filter(
            StoreUserRequest::assignableRoleOptionsFor($actor),
            fn (array $role): bool => $search === '' || str_contains(mb_strtolower($role['name']), $search),
        ));

        return response()->json(['data' => $roles, 'current_page' => 1, 'last_page' => 1]);
    }

    /**
     * Creates the user and, when the admin has a brain perimeter, makes them a member of the
     * admin's organisation so they do not sign in to an empty brain.
     */
    public function store(StoreUserRequest $request, CreateUserAction $createUser, SessionPerimeterService $sessionPerimeters): RedirectResponse
    {
        $actor = $request->user();
        $actorPrincipal = $actor instanceof User ? $sessionPerimeters->personPrincipal($actor) : null;

        $createUser->execute(
            $request->string('first_name')->toString(),
            $request->filled('last_name') ? $request->string('last_name')->toString() : null,
            $request->filled('username') ? $request->string('username')->toString() : null,
            $request->string('email')->toString(),
            $request->string('password')->toString(),
            $request->roles(),
            $request->boolean('is_active', true),
            organisation: $actorPrincipal?->organisation,
            groupIds: $request->groupIds(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('User created.')]);

        return to_route('users.index');
    }

    public function update(
        UpdateUserRequest $request,
        User $user,
        UpdateUserAction $updateUser,
        SessionPerimeterService $sessionPerimeters,
    ): RedirectResponse {
        $actor = $request->user();
        $actorPrincipal = $actor instanceof User ? $sessionPerimeters->personPrincipal($actor) : null;

        $updateUser->execute(
            $user,
            $request->string('first_name')->toString(),
            $request->filled('last_name') ? $request->string('last_name')->toString() : null,
            $request->filled('username') ? $request->string('username')->toString() : null,
            $request->string('email')->toString(),
            $request->filled('password') ? $request->string('password')->toString() : null,
            $request->roles(),
            $request->isActive(),
            $request->groupIds(),
            $actorPrincipal?->organisation_id,
            $request->managedGroupIds(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('User updated.')]);

        return to_route('users.index');
    }

    public function destroy(User $user, DeleteUserAction $deleteUser, Request $request): RedirectResponse
    {
        Gate::authorize('delete', $user);

        $actor = $request->user();
        $deleteUser->execute($user, $actor instanceof User ? $actor : null);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('User deleted.')]);

        return to_route('users.index');
    }
}
