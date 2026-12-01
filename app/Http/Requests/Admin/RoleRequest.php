<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\PermissionsTeamContextService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a custom role for both create and update. The actor may only put permissions
 * they hold into a role.
 *
 * Copied from excubia-app.
 */
class RoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $role = $this->route('role');

        return $role instanceof Role
            ? (bool) $this->user()?->can('update', $role)
            : (bool) $this->user()?->can('create', Role::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $role = $this->route('role');
        $actor = $this->user();
        $heldPermissions = $actor instanceof User ? app(EffectivePermissionResolverService::class)->permissionsFor($actor) : [];

        return [
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::notIn(RoleEnum::values()),
                // One definition per name wherever it is assigned by name (#434): an
                // organisation role is unique among the global roles and its organisation's; a
                // global role among every role, since each organisation sees it. Another
                // organisation's names neither clash with nor leak to an organisation admin.
                Rule::unique('roles', 'name')
                    ->ignore($role instanceof Role ? $role->id : null)
                    ->where(fn (QueryBuilder $roles) => $this->roleOrganisationId() === null
                        ? $roles
                        : $roles->where(fn (QueryBuilder $visible) => $visible
                            ->whereNull('organisation_id')
                            ->orWhere('organisation_id', $this->roleOrganisationId()))),
            ],
            'permissions' => ['array'],
            'permissions.*' => ['string', 'distinct', Rule::enum(PermissionEnum::class), Rule::in($heldPermissions)],
        ];
    }

    /** The organisation of the role being saved: the bound role's, or a new role's. */
    private function roleOrganisationId(): ?string
    {
        $role = $this->route('role');

        return $role instanceof Role ? $role->organisation_id : $this->organisationIdOfNewRole();
    }

    /**
     * The organisation a created role belongs to (#434): none (a global role) for the instance
     * super-admin, otherwise the actor's current organisation, so an organisation admin's role
     * never becomes a definition every organisation shares.
     */
    public function organisationIdOfNewRole(): ?string
    {
        $actor = $this->user();
        $organisationId = $actor instanceof User ? app(PermissionsTeamContextService::class)->listedOrganisationIdFor($actor) : '';

        return $organisationId === '' ? throw new AuthorizationException : $organisationId;
    }

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        return array_values(array_filter($this->array('permissions'), is_string(...)));
    }
}
