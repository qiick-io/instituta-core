<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AdminChangeKindEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\PermissionEnum;
use App\Enums\ReviewBlockEnum;
use App\Enums\RoleEnum;
use App\Exceptions\ContractException;
use App\Models\Company;
use App\Models\OrganisationInvitation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\ReviewDecisionEntry;
use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\PermissionsTeamContextService;
use App\Services\Authorization\RoleGrantService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDOException;

/**
 * Describes an admin change that an agent prepared (#812): what it does, whether this person may do it
 * now, and a digest of everything it depends on. It changes nothing. The same reading serves the
 * agent's call, the confirmation page and the confirmation, so none of them can show another change.
 *
 * Rights are judged on the person, in the organisation of the set, and never on the caller: a
 * credential has no super-admin bypass, and a browser session can be in another organisation.
 *
 * @phpstan-type Retention array{activity_retention_days: int, activity_keep_latest: int, activity_max_rows: int|null}
 * @phpstan-type RetentionChange array{key: string, value: int, expected_value: int|null}
 * @phpstan-type Described array{change: array<string, mixed>, summary: string, digest: string, block: ReviewBlockEnum|null, is_high_impact: bool}
 */
final readonly class AdminChangeService
{
    private const int DIGEST_VERSION = 1;

    /** Every other permission manages something, also one that is added later. */
    private const string READ_ONLY_PERMISSION_PREFIX = 'can-show-';

    public function __construct(
        private EffectivePermissionResolverService $permissions,
        private PermissionsTeamContextService $teams,
        private RoleGrantService $grants,
        private SettingsRepositoryService $settings,
        private ActivityRetentionService $retention,
        private ProposalTextScanService $scan,
    ) {}

    /**
     * Runs in this organisation's role context, whatever the caller's is.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function inOrganisation(string $organisationId, User $person, Closure $callback): mixed
    {
        $previous = getPermissionsTeamId();
        $this->teams->setOrganisation($organisationId, $person);

        try {
            return $callback();
        } finally {
            $this->teams->setOrganisation(is_string($previous) ? $previous : null, $person);
        }
    }

    /**
     * The submitted entry by the IDs of its targets. Unknown and foreign targets get the same answer.
     *
     * @param  array<string, mixed>  $input  Validated by the tool.
     * @return array<string, mixed>
     *
     * @throws ContractException
     */
    public function resolve(string $organisationId, AdminChangeKindEnum $kind, #[\SensitiveParameter] array $input): array
    {
        return match ($kind) {
            AdminChangeKindEnum::InviteUser => [
                'email' => Str::lower($input['email']),
                'role_ids' => $this->roleIds($organisationId, $input['roles']),
                'company_id' => isset($input['client_id']) ? $this->company($organisationId, $input['client_id'])->id ?? throw $this->notFound() : null,
                'product_id' => isset($input['product_id']) ? $this->product($organisationId, $input['product_id'])->id ?? throw $this->notFound() : null,
            ],
            AdminChangeKindEnum::ChangeUserRoles => [
                'user_id' => $this->member($organisationId, $input['user_id'])->public_id ?? throw $this->notFound(),
                'add_role_ids' => $this->roleIds($organisationId, $input['add_roles'] ?? []),
                'remove_role_ids' => $this->roleIds($organisationId, $input['remove_roles'] ?? []),
            ],
            AdminChangeKindEnum::ChangeRolePermissions => [
                'role_id' => $this->roleIds($organisationId, [$input['role']])[0],
                'add_permissions' => self::sorted($input['add_permissions'] ?? []),
                'remove_permissions' => self::sorted($input['remove_permissions'] ?? []),
            ],
            AdminChangeKindEnum::ShortenRetention => ['retention' => array_values($input['retention'])],
        };
    }

    /**
     * What identifies the target, so one set never changes it twice.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function target(array $payload): string
    {
        return (string) ($payload['email'] ?? $payload['user_id'] ?? $payload['role_id'] ?? 'retention');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return Described|null Null when a target no longer exists.
     */
    public function describe(string $organisationId, User $person, AdminChangeKindEnum $kind, #[\SensitiveParameter] array $payload): ?array
    {
        return $this->inOrganisation($organisationId, $person, function () use ($organisationId, $person, $kind, $payload): ?array {
            $this->permissions->forget($person);
            $described = match ($kind) {
                AdminChangeKindEnum::InviteUser => $this->invitation($organisationId, $person, $payload),
                AdminChangeKindEnum::ChangeUserRoles => $this->userRoles($organisationId, $person, $payload),
                AdminChangeKindEnum::ChangeRolePermissions => $this->rolePermissions($organisationId, $person, $payload),
                AdminChangeKindEnum::ShortenRetention => $this->shorterRetention($person, $payload),
            };

            if ($described === null) {
                return null;
            }

            $state = $described['state'];
            unset($described['state']);

            return [
                ...$described,
                // Keyed, because it outlives the payload and an email address is easy to guess.
                'digest' => hash_hmac('sha256', json_encode([
                    self::DIGEST_VERSION, $organisationId, $kind->value, $payload, $described['change'], $state,
                ], JSON_THROW_ON_ERROR), config()->string('app.key')),
            ];
        });
    }

    /**
     * Call it under the super-admin mutex and the organisation lock, before describe(). InnoDB keeps the
     * snapshot of the first plain read, which can predate a role change that this confirmation waited
     * for. A locking read sees it: when the two differ, the whole transaction starts over.
     *
     * @param  list<ReviewDecisionEntry>  $entries
     *
     * @throws PDOException SQLSTATE 40001
     */
    public function assertCurrentSnapshot(string $organisationId, User $person, array $entries): void
    {
        $payloads = array_map(static fn (ReviewDecisionEntry $entry): array => $entry->payload ?? [], $entries);
        $userIds = [$person->id, ...User::query()->whereIn('public_id', array_column($payloads, 'user_id'))
            ->orWhereIn('email', array_column($payloads, 'email'))->orderBy('id')->lockForUpdate()->pluck('id')->all()];
        $changedRoleIds = array_column($payloads, 'role_id');
        $inOrganisation = static fn (QueryBuilder $query): QueryBuilder => $query->whereNull('organisation_id')->orWhere('organisation_id', $organisationId);
        $groupIds = DB::table('user_group_user')->whereIn('user_id', $userIds)->select('user_group_id');

        $reads = [
            DB::table('users')->whereIn('id', $userIds)->select(['id', 'email', 'is_active', 'deleted_at'])->orderBy('id'),
            DB::table('principals')->where('organisation_id', $organisationId)->whereIn('user_id', $userIds)->select(['id', 'deactivated_at', 'expires_at'])->orderBy('id'),
            DB::table('roles')->where($inOrganisation)->select(['id', 'name', 'organisation_id'])->orderBy('id'),
            DB::table('role_has_permissions')->whereIn('role_id', DB::table('roles')->where($inOrganisation)->select('id'))->orderBy('role_id')->orderBy('permission_id'),
            DB::table('model_has_roles')->where(static fn (QueryBuilder $held) => $held->whereIn('model_id', $userIds)->orWhereIn('role_id', $changedRoleIds))
                ->orderBy('role_id')->orderBy('model_id')->orderBy('organisation_id'),
            DB::table('user_group_user')->whereIn('user_id', $userIds)->select(['user_group_id', 'user_id', 'starts_at', 'expires_at'])->orderBy('user_group_id')->orderBy('user_id'),
            DB::table('user_group_role')->where(static fn (QueryBuilder $held) => $held->whereIn('user_group_id', $groupIds)->orWhereIn('role_id', $changedRoleIds))
                ->select(['user_group_id', 'role_id'])->orderBy('user_group_id')->orderBy('role_id'),
            DB::table('organisation_invitations')->where('organisation_id', $organisationId)->whereNull('accepted_at')->select(['id', 'email'])->orderBy('id'),
        ];

        foreach ($reads as $read) {
            // The locking read comes first, so nothing can change between the two.
            $committed = (clone $read)->useWritePdo()->lockForUpdate()->get()->all();

            if ($committed != $read->useWritePdo()->get()->all()) {
                throw new PDOException('SQLSTATE[40001]: Serialization failure: access changed after this transaction started; retry the transaction.', 40001);
            }
        }

        $this->settings->reloadForUpdate();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return Retention
     */
    public function retentionAfter(array $payload): array
    {
        /** @var Retention $after */
        $after = [...$this->settings->activityRetention(), ...array_column($payload['retention'], 'value', 'key')];

        return $after;
    }

    /**
     * What the next purges would delete. For the page only: it can take a few seconds and changes by the minute.
     *
     * @param  array<string, mixed>  $payload
     * @return array{entries: int, is_at_least: bool, before: string}|null
     */
    public function purgePreview(array $payload): ?array
    {
        return $this->retention->preview($this->retentionAfter($payload));
    }

    /**
     * @param  array<array-key, int>  $roleIds
     * @return Collection<int, Role>
     */
    public function roles(string $organisationId, array $roleIds): Collection
    {
        return $this->definitions($organisationId)->whereKey($roleIds)->with('permissions:id,name')->orderBy('name')->orderBy('id')->get();
    }

    /** An active member of this organisation. */
    public function member(string $organisationId, string $publicId): ?User
    {
        return User::query()->useWritePdo()->where('public_id', Str::lower($publicId))
            ->whereHas('principals', static fn (Builder $principals) => $principals->active()
                ->where('organisation_id', $organisationId)->where('type', Principal::HUMAN_TYPE))->first();
    }

    public function company(string $organisationId, ?string $id): ?Company
    {
        return $id === null ? null : Company::query()->where('organisation_id', $organisationId)->find($id);
    }

    public function product(string $organisationId, ?string $id): ?Product
    {
        return $id === null ? null : Product::query()->whereHas('company', static fn (Builder $companies) => $companies->where('organisation_id', $organisationId))->find($id);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{change: array<string, mixed>, summary: string, state: mixed, block: ReviewBlockEnum|null, is_high_impact: bool}|null
     */
    private function invitation(string $organisationId, User $person, array $payload): ?array
    {
        $roles = $this->roles($organisationId, $payload['role_ids']);
        $company = $this->company($organisationId, $payload['company_id']);
        $product = $this->product($organisationId, $payload['product_id']);

        if ($roles->count() !== count($payload['role_ids']) || ($payload['company_id'] !== null && $company === null) || ($payload['product_id'] !== null && $product === null)) {
            return null;
        }

        $email = $payload['email'];
        $domain = Str::afterLast($email, '@');
        $members = static fn (): Builder => User::query()->whereHas('principals', static fn (Builder $principals) => $principals->active()->where('organisation_id', $organisationId));
        $openInvitations = OrganisationInvitation::query()->where('organisation_id', $organisationId)->where('email', $email)->whereNull('accepted_at')->orderBy('id')->pluck('public_id')->all();
        $permissions = $this->permissionNames($roles);
        $scopeName = $product->name ?? $company->name ?? null;

        return [
            'change' => [
                'email' => $email,
                // The tool accepts letters, digits, dots and hyphens in a domain, so it holds no wildcard.
                'is_new_domain' => ! $members()->where('email', 'like', '%@'.$domain)->exists(),
                'replaces_invitation' => $openInvitations !== [],
                'roles' => $this->roleNames($roles),
                'permissions' => $permissions,
                'scope_type' => match (true) {
                    $product !== null => 'product',
                    $company !== null => 'company',
                    default => 'organisation',
                },
                'scope_name' => $scopeName === null ? null : $this->scan->visible($scopeName),
            ],
            'summary' => $scopeName === null
                ? (string) __('Invites one person to the whole organisation with the roles: :roles.', ['roles' => implode(', ', $this->roleNames($roles))])
                : (string) __('Invites one person to :scope with the roles: :roles.', ['scope' => $this->scan->visible($scopeName), 'roles' => implode(', ', $this->roleNames($roles))]),
            'state' => [$this->definitionState($roles), $openInvitations],
            'block' => match (true) {
                ! $this->permissions->isWithinOwnerCeiling($person, PermissionEnum::CanCreateUsers) || ! $this->canGrant($organisationId, $person, $roles) => ReviewBlockEnum::Permission,
                $members()->where('email', $email)->exists() => ReviewBlockEnum::AlreadyMember,
                default => null,
            },
            'is_high_impact' => self::managesSomething($permissions),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{change: array<string, mixed>, summary: string, state: mixed, block: ReviewBlockEnum|null, is_high_impact: bool}|null
     */
    private function userRoles(string $organisationId, User $person, array $payload): ?array
    {
        $user = $this->member($organisationId, $payload['user_id']);
        $changed = $this->roles($organisationId, [...$payload['add_role_ids'], ...$payload['remove_role_ids']]);

        if ($user === null || $changed->count() !== count(array_unique([...$payload['add_role_ids'], ...$payload['remove_role_ids']]))) {
            return null;
        }

        $this->permissions->forget($user);
        $heldIds = $this->heldRoleIds($user);
        $groups = $user->groups()->where(static fn (Builder $visible) => $visible->whereNull('user_groups.organisation_id')->orWhere('user_groups.organisation_id', $organisationId))->orderBy('user_groups.id')->get();
        $groupRoleIds = self::integers(DB::table('user_group_role')->whereIn('user_group_id', $groups->modelKeys())->orderBy('role_id')->pluck('role_id')->all());
        $afterIds = array_values(array_unique([...array_diff($heldIds, $payload['remove_role_ids']), ...$payload['add_role_ids']]));
        $before = $this->roles($organisationId, $heldIds);
        $after = $this->roles($organisationId, $afterIds);
        $fromGroups = $this->roles($organisationId, $groupRoleIds);
        $permissionsBefore = $this->permissionNames($before->concat($fromGroups));
        $permissionsAfter = $this->permissionNames($after->concat($fromGroups));
        $isUnchanged = array_intersect($payload['add_role_ids'], $heldIds) !== [] || array_diff($payload['remove_role_ids'], $heldIds) !== []
            || array_intersect($payload['add_role_ids'], $payload['remove_role_ids']) !== [];

        return [
            'change' => [
                'user_id' => $user->public_id,
                'name' => $this->scan->visible($user->name),
                'email' => $user->email,
                'roles_before' => $this->roleNames($before),
                'roles_after' => $this->roleNames($after),
                'group_roles' => $this->roleNames($fromGroups),
                'permissions_added' => array_values(array_diff($permissionsAfter, $permissionsBefore)),
                'permissions_removed' => array_values(array_diff($permissionsBefore, $permissionsAfter)),
            ],
            'summary' => (string) __('Changes the roles of :name from “:before” to “:after”.', [
                'name' => $this->scan->visible($user->name), 'before' => implode(', ', $this->roleNames($before)), 'after' => implode(', ', $this->roleNames($after)),
            ]),
            'state' => [
                $user->id, $user->is_active, $heldIds, $groups->modelKeys(), $groupRoleIds,
                $this->definitionState($changed->concat($before)->concat($fromGroups)->unique('id')->sortBy('id')->values()),
            ],
            'block' => match (true) {
                $user->is($person) => ReviewBlockEnum::OwnAccess,
                // As on the user page: nobody edits an account that holds more than they could grant.
                ! $this->permissions->isWithinOwnerCeiling($person, PermissionEnum::CanEditUsers) || $this->permissions->holdsSuperAdminRole($user)
                    || ! $this->canGrant($organisationId, $person, $changed->concat($before)->concat($fromGroups)) => ReviewBlockEnum::Permission,
                $isUnchanged => ReviewBlockEnum::NoChange,
                $afterIds === [] => ReviewBlockEnum::NoRoleLeft,
                default => null,
            },
            'is_high_impact' => self::managesSomething($this->permissionNames($changed)),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{change: array<string, mixed>, summary: string, state: mixed, block: ReviewBlockEnum|null, is_high_impact: bool}|null
     */
    private function rolePermissions(string $organisationId, User $person, array $payload): ?array
    {
        $role = $this->roles($organisationId, [$payload['role_id']])->first();

        if ($role === null) {
            return null;
        }

        ['add_permissions' => $added, 'remove_permissions' => $removed] = $payload;
        $current = $this->permissionNames(new Collection([$role]));
        $isInstanceWide = $role->organisation_id === null;
        $isAllowed = RoleEnum::tryFrom($role->name) === null
            && $this->permissions->isWithinOwnerCeiling($person, PermissionEnum::CanEditRoles)
            // Every organisation shares a global role, so only a super-admin changes it.
            && (! $isInstanceWide || $this->permissions->isOwnerSuperAdmin($person))
            && $this->holdsAll($person, [...$current, ...$added]);

        return [
            'change' => [
                'role' => $this->scan->visible($role->name),
                'permissions_before' => $current,
                'permissions_after' => $this->permissionsAfter($role, $payload),
                'permissions_added' => $added,
                'permissions_removed' => $removed,
                'people_count' => User::query()->whereIn('id', DB::table('model_has_roles')->where('role_id', $role->id)->where('model_type', (new User)->getMorphClass())->select('model_id'))
                    ->orWhereIn('id', DB::table('user_group_user')->whereIn('user_group_id', DB::table('user_group_role')->where('role_id', $role->id)->select('user_group_id'))->select('user_id'))->count(),
                'is_instance_wide' => $isInstanceWide,
            ],
            'summary' => (string) __('Changes the permissions of the role “:role”. Adds: :added. Removes: :removed.', [
                'role' => $this->scan->visible($role->name), 'added' => $added === [] ? '–' : implode(', ', $added), 'removed' => $removed === [] ? '–' : implode(', ', $removed),
            ]),
            'state' => $this->definitionState(new Collection([$role])),
            'block' => match (true) {
                ! $isAllowed => ReviewBlockEnum::Permission,
                array_intersect($added, [...$current, ...$removed]) !== [] || array_diff($removed, $current) !== [] => ReviewBlockEnum::NoChange,
                default => null,
            },
            'is_high_impact' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{change: array<string, mixed>, summary: string, state: mixed, block: ReviewBlockEnum|null, is_high_impact: bool}
     */
    private function shorterRetention(User $person, array $payload): array
    {
        /** @var list<RetentionChange> $changes */
        $changes = $payload['retention'];
        $current = $this->settings->activityRetention();
        $values = array_map(static fn (array $change): array => ['key' => $change['key'], 'before' => $current[$change['key']], 'after' => $change['value']], $changes);

        return [
            'change' => ['retention' => $values],
            'summary' => (string) __('Shortens the activity log and deletes older entries for good: :changes.', ['changes' => implode(', ', array_map(
                static fn (array $value): string => $value['key'].' '.($value['before'] ?? 'null').' → '.$value['after'], $values,
            ))]),
            // All three decide together what is deleted.
            'state' => $current,
            'block' => match (true) {
                // A named check, as for every instance setting. The super-admin bypass stays withheld from credentials.
                ! $this->permissions->isOwnerSuperAdmin($person) => ReviewBlockEnum::Permission,
                array_any($changes, static fn (array $change): bool => $change['expected_value'] !== $current[$change['key']]) => ReviewBlockEnum::Changed,
                array_any($changes, static fn (array $change): bool => ! ActivityRetentionService::isShorter($current[$change['key']], $change['value'])) => ReviewBlockEnum::NotShorter,
                default => null,
            },
            'is_high_impact' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    public function permissionsAfter(Role $role, array $payload): array
    {
        return self::sorted([...array_diff($this->permissionNames(new Collection([$role])), $payload['remove_permissions']), ...$payload['add_permissions']]);
    }

    /** @return list<int> The roles given to this person directly, in the current role context. */
    public function heldRoleIds(User $user): array
    {
        return self::integers($user->roles()->orderBy('roles.id')->pluck('roles.id')->all());
    }

    /** @return Builder<Role> */
    private function definitions(string $organisationId): Builder
    {
        return Role::query()->where('guard_name', 'web')
            ->where(static fn (Builder $visible) => $visible->whereNull('organisation_id')->orWhere('organisation_id', $organisationId));
    }

    /**
     * By name, as instituta_admin lists them. The organisation's own role comes first, as when a role is assigned.
     *
     * @param  list<string>  $names
     * @return list<int>
     *
     * @throws ContractException
     */
    private function roleIds(string $organisationId, array $names): array
    {
        $ids = $names === [] ? [] : self::integers($this->definitions($organisationId)->whereIn('name', $names)
            ->orderByRaw('CASE WHEN organisation_id IS NULL THEN 1 ELSE 0 END')->orderBy('id')->get(['id', 'name'])->unique('name')->modelKeys());

        if (count($ids) !== count($names)) {
            throw $this->notFound();
        }

        sort($ids);

        return $ids;
    }

    /**
     * "You can only grant what you hold". Nobody grants super-admin here.
     *
     * @param  Collection<int, Role>  $roles
     */
    private function canGrant(string $organisationId, User $person, Collection $roles): bool
    {
        if ($roles->contains('name', RoleEnum::SuperAdmin->value)) {
            return false;
        }

        $grantable = $this->permissions->isOwnerSuperAdmin($person)
            ? $this->definitions($organisationId)->pluck('id')->all()
            : $this->grants->grantableRoles($person)->modelKeys();

        return array_diff($roles->modelKeys(), $grantable) === [];
    }

    /** @param array<array-key, string> $names */
    private function holdsAll(User $person, array $names): bool
    {
        return array_all($names, fn (string $name): bool => ($permission = PermissionEnum::tryFrom($name)) !== null && $this->permissions->isWithinOwnerCeiling($person, $permission));
    }

    /** @param list<string> $permissions */
    private static function managesSomething(array $permissions): bool
    {
        return array_any($permissions, static fn (string $name): bool => ! str_starts_with($name, self::READ_ONLY_PERMISSION_PREFIX) && $name !== PermissionEnum::CanUseAi->value);
    }

    /**
     * @param  Collection<int, Role>  $roles
     * @return list<string>
     */
    private function permissionNames(Collection $roles): array
    {
        return self::sorted($roles->flatMap(static fn (Role $role) => $role->permissions->pluck('name'))->all());
    }

    /**
     * @param  Collection<int, Role>  $roles
     * @return list<string>
     */
    private function roleNames(Collection $roles): array
    {
        return array_values($roles->map(fn (Role $role): string => $this->scan->visible($role->name))->unique()->all());
    }

    /**
     * What each role is and allows, so a changed role is a changed entry.
     *
     * @param  Collection<int, Role>  $roles
     * @return list<array{int, string, string|null, list<string>}>
     */
    private function definitionState(Collection $roles): array
    {
        return array_values($roles->map(fn (Role $role): array => [(int) $role->id, $role->name, $role->organisation_id, $this->permissionNames(new Collection([$role]))])->all());
    }

    private function notFound(): ContractException
    {
        return new ContractException(ContractErrorCodeEnum::NotFound, 'A person, role, client or product was not found. List them with instituta_admin, views structure and members.');
    }

    /**
     * @param  array<array-key, string>  $values
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<int>
     */
    private static function integers(array $values): array
    {
        return array_values(array_unique(array_map(static fn (mixed $value): int => (int) $value, $values)));
    }
}
