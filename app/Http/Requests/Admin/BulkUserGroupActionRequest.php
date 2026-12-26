<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Rules\RecordIdRule;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\RoleGrantService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Validator;
use LogicException;
use Qiick\Access\Contracts\TeamContextContract;

/**
 * Validates bulk delete, restore and permanent delete of user groups.
 *
 * The whole batch is rejected when it touches a group carrying a role the actor could not
 * grant (the same reach rule as UserGroupPolicy).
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
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', Rule::in(self::ACTIONS)],
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['required', new RecordIdRule, $this->writableGroupRule()],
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
        $groups = Rule::exists('user_groups', 'id')->where('organisation_id', app(TeamContextContract::class)->currentId());

        return $isSuperAdmin ? $groups : $groups->where('is_instance', false);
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

            if (! $actor instanceof User || ! app(RoleGrantService::class)->canGrantGroups($actor, $this->groupIds())) {
                $validator->errors()->add('ids', __('You cannot change groups that carry roles you cannot grant.'));
            }
        }];
    }

    /**
     * The validated IDs, the same for the grant check and the action.
     *
     * @return list<int>
     */
    public function groupIds(): array
    {
        return RecordIdRule::parseList($this->array('ids')) ?? throw new LogicException('Group IDs are read only after validation.');
    }
}
