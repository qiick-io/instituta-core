<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\RoleGrantService;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Validator;
use LogicException;
use Qiick\Access\Contracts\TeamContextContract;

/**
 * Validates bulk delete, restore and permanent delete of user groups.
 *
 * The whole batch is rejected when it touches a group carrying a role the actor could not
 * grant (the same reach rule as UserGroupPolicy). Forms send the public UUID, as the other
 * group routes do.
 *
 * Copied from externa-core.
 */
class BulkUserGroupActionRequest extends FormRequest
{
    /** @var list<string> */
    public const ACTIONS = ['delete', 'restore', 'force_delete'];

    /**
     * Require the permission that matches the requested bulk action.
     */
    public function authorize(): bool
    {
        $permission = match ($this->input('action')) {
            'restore' => PermissionEnum::CanRestoreGroups,
            'force_delete' => PermissionEnum::CanForceDeleteGroups,
            default => PermissionEnum::CanDeleteGroups,
        };
        $actor = $this->user();

        return $actor instanceof User
            && app(EffectivePermissionResolverService::class)->hasPermission($actor, $permission->value);
    }

    /**
     * @return array<string, list<Exists|In|string>>
     */
    public function rules(): array
    {
        $rules = self::inputRules();
        $rules['ids.*'][] = $this->writableGroupRule();

        return $rules;
    }

    /**
     * The shape can be checked before step-up without looking up any group.
     *
     * @return array<string, list<In|string>>
     */
    public static function inputRules(): array
    {
        return [
            'action' => ['required', 'string', Rule::in(self::ACTIONS)],
            'ids' => ['required', 'array', 'list', 'min:1'],
            'ids.*' => ['bail', 'required', 'uuid', 'distinct:ignore_case'],
        ];
    }

    /**
     * The boundary WriteResourceGroupAction enforces, also for an instance super-admin: groups of
     * the current organisation, and the instance group only for a super-admin. A group outside it
     * is refused like one that does not exist, before anything is written.
     */
    private function writableGroupRule(): Exists
    {
        $actor = $this->user();
        $isSuperAdmin = $actor instanceof User && app(EffectivePermissionResolverService::class)->isSuperAdmin($actor);
        $organisationId = app(TeamContextContract::class)->currentId();
        $groups = Rule::exists('user_groups', 'public_id');

        return $isSuperAdmin
            ? $groups->where(fn (Builder $query) => $query->where('organisation_id', $organisationId)->orWhere('is_instance', true))
            : $groups->where('organisation_id', $organisationId)->where('is_instance', false);
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $actor = $this->user();
            $groups = UserGroup::withTrashed()->whereIn('public_id', $this->array('ids'))->get();
            if ($groups->contains(static fn (UserGroup $group): bool => $group->is_instance)) {
                $validator->errors()->add('ids', __('The instance super-admin group cannot be deleted or restored.'));

                return;
            }

            if (! $actor instanceof User || ! app(RoleGrantService::class)->canGrantGroups($actor, $this->groupIds())) {
                $validator->errors()->add('ids', __('You cannot change groups that carry roles you cannot grant.'));
            }
        }];
    }

    /**
     * The validated IDs as internal keys, the same for the grant check and the action.
     *
     * @return list<int>
     */
    public function groupIds(): array
    {
        $publicIds = array_values(array_filter($this->array('ids'), is_string(...)));
        $ids = UserGroup::withTrashed()->whereIn('public_id', $publicIds)->pluck('id')->all();

        return $ids === [] ? throw new LogicException('Group IDs are read only after validation.') : array_values(array_map(intval(...), $ids));
    }
}
