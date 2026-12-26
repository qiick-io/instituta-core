<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Http\Requests\Concerns\ValidatesAreaLimitsTrait;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Rules\RecordIdRule;
use App\Services\Authorization\InstanceSuperAdminGroupService;
use App\Services\Authorization\RoleGrantService;
use App\Services\GroupBrainScopesService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

/**
 * Validates a new user group with its members and roles. The actor may only attach roles
 * they could grant directly (RoleGrantService): members inherit them.
 *
 * Copied from externa-core; limits match `STRING_LIMITS` in the frontend.
 */
class StoreUserGroupRequest extends FormRequest
{
    use ValidatesAreaLimitsTrait;

    public const NAME_MAX_LENGTH = 255;

    public const DESCRIPTION_MAX_LENGTH = 1000;

    public function authorize(): bool
    {
        return Gate::allows('create', UserGroup::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:'.self::NAME_MAX_LENGTH,
                $this->uniqueNameRule(),
                $this->reservedNameRule(),
            ],
            'description' => ['nullable', 'string', 'max:'.self::DESCRIPTION_MAX_LENGTH],
            'user_ids' => ['sometimes', 'array'],
            // Only members the actor may see: never a user of another organisation (#434).
            'user_ids.*' => ['uuid', 'distinct', Rule::in($this->visibleUserPublicIds())],
            'role_ids' => ['sometimes', 'array'],
            'role_ids.*' => [new RecordIdRule, 'distinct', Rule::in($this->grantableRoleIds())],
            // Brain access (#258): '' removes it; otherwise a scope the actor owns, with a role.
            'brain_scope' => ['sometimes', 'nullable', 'string', Rule::in(array_column($this->brainScopeOptions(), 'value'))],
            'brain_role' => ['required_with_all:brain_scope', 'nullable', Rule::enum(BrainRoleEnum::class)],
            // Limits on that access (#334): no area and no prefix mean the whole scope.
            'brain_max_visibility' => ['sometimes', 'nullable', Rule::enum(VisibilityEnum::class)],
            ...self::areaLimitRules('brain_areas', 'brain_path_prefix', $this->brainAreaOptions()),
        ];
    }

    /**
     * The instance super-admin group's display name cannot be claimed by organisation groups.
     * Updating the existing instance group may keep the reserved name.
     *
     * @return \Closure(string, mixed, \Closure(string): void): void
     */
    protected function reservedNameRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (! is_string($value) || $value !== InstanceSuperAdminGroupService::GROUP_NAME) {
                return;
            }

            if ($this instanceof UpdateUserGroupRequest) {
                $group = $this->route('group');

                if ($group instanceof UserGroup && $group->is_instance) {
                    return;
                }
            }

            $fail(__('This group name is reserved for the instance super-admin group.'));
        };
    }

    /**
     * Internal member ids when the payload has public UUIDs; null keeps the current members.
     *
     * @return list<int>|null
     */
    public function userIds(): ?array
    {
        if (! $this->has('user_ids')) {
            return null;
        }

        $publicIds = array_values(array_map(strval(...), $this->array('user_ids')));

        return array_values(array_map(
            intval(...),
            User::query()->whereIn('public_id', $publicIds)->pluck('id')->all(),
        ));
    }

    /**
     * Public ids of the users the actor may list, among those the payload names.
     *
     * @return list<string>
     */
    private function visibleUserPublicIds(): array
    {
        $actor = $this->user();

        if (! $actor instanceof User) {
            return [];
        }

        return array_values(User::query()
            ->visibleTo($actor)
            // Only well-formed UUIDs reach the query: PostgreSQL rejects anything else in a uuid column.
            ->whereIn('public_id', array_values(array_filter($this->array('user_ids'), static fn (mixed $publicId): bool => is_string($publicId) && Str::isUuid($publicId))))
            ->pluck('public_id')
            ->all());
    }

    /**
     * Role ids when the payload has them; null keeps the current roles.
     *
     * @return list<int>|null
     */
    public function roleIds(): ?array
    {
        return $this->has('role_ids') ? array_values(array_map(intval(...), $this->array('role_ids'))) : null;
    }

    /**
     * The group's brain access when the payload has it: an empty list removes it, null keeps it.
     *
     * @return list<array{organisation_id: string, scope_type: string, scope_id: string, role: string, max_visibility: string|null, areas: list<string>, path_prefixes: list<string>}>|null
     */
    public function brainAccess(): ?array
    {
        if (! $this->has('brain_scope')) {
            return null;
        }

        $scope = $this->string('brain_scope')->toString();
        $user = $this->user();
        $option = $scope === '' || ! $user instanceof User ? null : app(GroupBrainScopesService::class)->find($user, $scope);

        if ($option === null) {
            return [];
        }

        return [[
            'organisation_id' => $option['organisation_id'],
            'scope_type' => $option['scope_type'],
            'scope_id' => $option['scope_id'],
            'role' => $this->string('brain_role')->toString(),
            'max_visibility' => $this->filled('brain_max_visibility') ? $this->string('brain_max_visibility')->toString() : null,
            'areas' => array_values(array_map(strval(...), $this->array('brain_areas'))),
            'path_prefixes' => $this->filled('brain_path_prefix') ? [$this->string('brain_path_prefix')->toString()] : [],
        ]];
    }

    protected function uniqueNameRule(): Unique
    {
        return Rule::unique('user_groups', 'name')
            ->where('organisation_id', $this->groupNameOrganisationId())
            ->withoutTrashed();
    }

    protected function groupNameOrganisationId(): ?string
    {
        $organisationId = getPermissionsTeamId();

        return is_string($organisationId) ? $organisationId : null;
    }

    /**
     * @return list<array{value: string, label: string, organisation_id: string, scope_type: string, scope_id: string}>
     */
    private function brainScopeOptions(): array
    {
        $user = $this->user();

        return $user instanceof User ? app(GroupBrainScopesService::class)->optionsFor($user) : [];
    }

    /**
     * @return list<string>
     */
    private function brainAreaOptions(): array
    {
        $user = $this->user();

        return $user instanceof User ? app(GroupBrainScopesService::class)->areasFor($user) : [];
    }

    /**
     * Assignable roles the actor could grant to a user directly.
     *
     * @return list<int>
     */
    private function grantableRoleIds(): array
    {
        $actor = $this->user();

        if (! $actor instanceof User) {
            return [];
        }

        // The grantable definitions themselves, never every role that shares a grantable name (#434).
        return array_values(app(RoleGrantService::class)->grantableRoles($actor)
            ->filter(fn (Role $role): bool => $role->is_assignable)
            ->map(fn (Role $role): int => (int) $role->id)
            ->all());
    }
}
