<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\PermissionsTeamContextService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validates changes to a dashboard user. Users cannot deactivate themselves, and only a
 * super-admin may change their own roles or user groups.
 *
 * Copied from excubia-app.
 */
class UpdateUserRequest extends StoreUserRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('update', $this->target());
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $roleRules = $this->roleRules();
        $actor = $this->user();

        // An instance super-admin can clear the existing roles before a separate promotion.
        if ($actor instanceof User && app(EffectivePermissionResolverService::class)->isSuperAdmin($actor)) {
            $roleRules['roles'] = ['present', 'array'];
        }

        return [
            'first_name' => ['required', ...User::NAME_RULES],
            'last_name' => ['nullable', ...User::NAME_RULES],
            'username' => self::usernameRules($this->target()->id),
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)->ignore($this->target())],
            'password' => ['nullable', 'string', $this->passwordRule()],
            'is_active' => ['boolean'],
            ...$roleRules,
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $actor = $this->user();
            $target = $this->target();

            // A shared account's login and profile are instance-level (#434).
            if ($actor instanceof User && ! $actor->can('manageAccount', $target) && $this->changesAccount($target)) {
                $validator->errors()->add('email', __('Only the instance administrator can change the login or profile of a user who also belongs to another organisation.'));
            }

            if (! $target->is($actor)) {
                return;
            }

            if (! $this->boolean('is_active')) {
                $validator->errors()->add('is_active', __('You cannot deactivate yourself.'));
            }

            if (app(EffectivePermissionResolverService::class)->isSuperAdmin($target)) {
                return;
            }

            if ($this->hasChangedOwnRoles($target)) {
                $validator->errors()->add('roles', __('You cannot change your own roles.'));
            }

            if ($this->hasChangedOwnGroups($target)) {
                $validator->errors()->add('group_ids', __('You cannot change your own groups.'));
            }
        }];
    }

    /**
     * The active state the update writes: the payload's, or the user's current one when the
     * payload leaves it out. Authorization and persistence both read this one answer (#434).
     */
    public function isActive(): bool
    {
        return $this->has('is_active') ? $this->boolean('is_active') : $this->target()->is_active;
    }

    /**
     * The groups whose seats this update may add or remove (#434): null (all) for the instance
     * super-admin, otherwise the actor's organisation's live groups. Seats in any other group,
     * and in trashed groups (restoring one brings its members back), are left untouched.
     *
     * @return list<int>|null
     */
    public function managedGroupIds(): ?array
    {
        $actor = $this->user();

        if (! $actor instanceof User || app(PermissionsTeamContextService::class)->listedOrganisationIdFor($actor) === null) {
            return null;
        }

        return array_values(UserGroup::query()->visibleTo($actor)->pluck('id')->map(intval(...))->all());
    }

    /** Whether the payload changes the account itself rather than its roles or groups. */
    private function changesAccount(User $target): bool
    {
        return $this->string('first_name')->toString() !== $target->first_name
            || ($this->filled('last_name') ? $this->string('last_name')->toString() : null) !== $target->last_name
            || ($this->filled('username') ? mb_strtolower(trim($this->string('username')->toString())) : null) !== $target->username
            || $this->string('email')->toString() !== $target->email
            || $this->filled('password')
            || $this->isActive() !== $target->is_active;
    }

    /**
     * Group roles count like direct roles, so changing your own groups is a role change too.
     */
    private function hasChangedOwnGroups(User $target): bool
    {
        $requested = $this->groupIds();

        if ($requested === null) {
            return false;
        }

        $managed = $this->managedGroupIds();
        $current = $target->groups()->pluck('user_groups.id')->map(intval(...))
            ->filter(fn (int $groupId): bool => $managed === null || in_array($groupId, $managed, true))
            ->sort()->values()->all();

        return $current !== collect($requested)->unique()->sort()->values()->all();
    }

    private function hasChangedOwnRoles(User $target): bool
    {
        $current = $target->getRoleNames()->sort()->values()->all();
        $requested = collect($this->roles())->unique()->sort()->values()->all();

        return $current !== $requested;
    }

    private function target(): User
    {
        $target = $this->route('user');

        abort_unless($target instanceof User, 404);

        return $target;
    }
}
