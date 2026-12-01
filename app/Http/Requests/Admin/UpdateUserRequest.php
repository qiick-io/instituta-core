<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\EffectivePermissionResolverService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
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
        return [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'username' => self::usernameRules($this->target()->id),
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)->ignore($this->target())],
            'password' => ['nullable', 'string', Password::default()],
            'is_active' => ['boolean'],
            ...$this->roleRules(),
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
     * The requested groups plus the target's seats the actor cannot see (#434): an organisation
     * admin replaces only the seats in their organisation, never a shared user's other ones.
     *
     * @return list<int>|null
     */
    public function groupIds(): ?array
    {
        $requested = parent::groupIds();
        $actor = $this->user();

        if ($requested === null || ! $actor instanceof User) {
            return $requested;
        }

        $visibleGroupIds = UserGroup::query()->visibleTo($actor)->pluck('id')->map(intval(...))->all();
        $otherSeats = $this->target()->groups()->pluck('user_groups.id')->map(intval(...))
            ->reject(fn (int $groupId): bool => in_array($groupId, $visibleGroupIds, true))
            ->all();

        return array_values(array_unique([...$requested, ...$otherSeats]));
    }

    /** Whether the payload changes the account itself rather than its roles or groups. */
    private function changesAccount(User $target): bool
    {
        return $this->string('first_name')->toString() !== $target->first_name
            || ($this->filled('last_name') ? $this->string('last_name')->toString() : null) !== $target->last_name
            || ($this->filled('username') ? mb_strtolower(trim($this->string('username')->toString())) : null) !== $target->username
            || $this->string('email')->toString() !== $target->email
            || $this->filled('password')
            || $this->boolean('is_active', $target->is_active) !== $target->is_active;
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

        $current = $target->groups()->pluck('user_groups.id')->map(intval(...))->sort()->values()->all();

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
