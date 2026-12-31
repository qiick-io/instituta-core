<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Concerns\UsernameValidationRules;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\RoleGrantService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Qiick\Access\Passwords\PasswordPolicyService;

/**
 * Validates a new dashboard user. The actor may only grant roles they hold, directly or
 * through user groups.
 *
 * Copied from excubia-app.
 */
class StoreUserRequest extends FormRequest
{
    use UsernameValidationRules;

    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create', User::class);
    }

    /**
     * Normalize the username before validation so format and uniqueness see the stored form.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('username')) {
            $this->merge(['username' => self::normalizeUsername($this->input('username'))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'first_name' => ['required', ...User::NAME_RULES],
            'last_name' => ['nullable', ...User::NAME_RULES],
            'username' => self::usernameRules(),
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)],
            'password' => ['required', 'string', $this->passwordRule()],
            'is_active' => ['boolean'],
            ...$this->roleRules(),
        ];
    }

    /**
     * @return list<string>
     */
    public static function assignableRolesFor(?User $actor): array
    {
        return $actor === null ? [] : app(RoleGrantService::class)->grantableRoleNames($actor);
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public static function assignableRoleOptionsFor(?User $actor, bool $isByRoleId = false): array
    {
        if ($actor === null) {
            return [];
        }

        $grants = app(RoleGrantService::class);
        $roles = $isByRoleId ? $grants->grantableRoles($actor) : $grants->grantableNamedRoles($actor);

        return array_values($roles
            ->map(fn (Role $role): array => ['id' => (int) $role->id, 'name' => $role->name])
            ->all());
    }

    /**
     * @return list<string>
     */
    public function roles(): array
    {
        return array_values(array_filter($this->array('roles'), is_string(...)));
    }

    /**
     * Resolve submitted public UUIDs to internal group keys; null keeps the current groups.
     * The per-entry rules enforce organisation scope before the write.
     *
     * @return list<int>|null
     */
    public function groupIds(): ?array
    {
        if (! $this->has('group_ids')) {
            return null;
        }

        $publicIds = array_values(array_filter($this->array('group_ids'), Str::isUuid(...)));

        return array_values(array_map(intval(...), UserGroup::query()->whereIn('public_id', $publicIds)->pluck('id')->all()));
    }

    /**
     * Direct roles, plus user groups: joining a group grants its roles, so the actor may only
     * pick groups whose roles they could grant directly.
     *
     * @return array<string, array<mixed>>
     */
    protected function roleRules(): array
    {
        return [
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', 'distinct', Rule::in(self::assignableRolesFor($this->user()))],
            'group_ids' => ['sometimes', 'array', function (string $attribute, mixed $groupIds, Closure $fail): void {
                $actor = $this->user();

                if (is_array($groupIds) && (! $actor instanceof User || ! app(RoleGrantService::class)->canGrantGroups($actor, $this->groupIds() ?? []))) {
                    $fail(__('You cannot assign groups that carry roles you cannot grant.'));
                }
            }],
            'group_ids.*' => ['bail', 'required', 'uuid', 'distinct:ignore_case', function (string $attribute, mixed $publicId, Closure $fail): void {
                $actor = $this->user();

                // Only the groups of the actor's organisation (#434), never another organisation's.
                if (! $actor instanceof User || ! UserGroup::query()->visibleTo($actor)->where('public_id', $publicId)->exists()) {
                    $fail(__('The selected :attribute is invalid.'));
                }
            }],
        ];
    }

    /**
     * Password::defaults() checked against the account being saved, never the signed-in admin.
     */
    protected function passwordRule(): Password
    {
        $owner = User::passwordOwner($this->input('first_name'), $this->input('last_name'), $this->input('email'), $this->input('username'));

        return app(PasswordPolicyService::class)->forAccount($owner);
    }
}
