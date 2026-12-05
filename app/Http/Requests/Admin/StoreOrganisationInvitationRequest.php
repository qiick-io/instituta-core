<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use App\Services\Authorization\RoleGrantService;
use App\Services\SessionPerimeterService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Invite someone by email with Spatie roles the actor may grant and an optional scope.
 */
final class StoreOrganisationInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create', User::class);
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('email')) {
            $this->merge(['email' => strtolower(trim((string) $this->input('email')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', 'distinct', Rule::in(StoreUserRequest::assignableRolesFor($this->user()))],
            'company_id' => ['nullable', 'uuid', 'prohibits:product_id', 'exists:companies,id'],
            'product_id' => ['nullable', 'uuid', 'prohibits:company_id', 'exists:products,id'],
        ];
    }

    /**
     * @return list<string>
     */
    public function roles(): array
    {
        /** @var list<string> $roles */
        $roles = array_values(array_unique($this->validated('roles')));

        return $roles;
    }

    public function company(): ?Company
    {
        $companyId = $this->validated('company_id');

        return is_string($companyId) ? Company::query()->find($companyId) : null;
    }

    public function product(): ?Product
    {
        $productId = $this->validated('product_id');

        return is_string($productId) ? Product::query()->find($productId) : null;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $actor = $this->user();

            if (! $actor instanceof User) {
                return;
            }

            /** @var list<string> $roles */
            $roles = array_values(array_filter(
                is_array($this->input('roles')) ? $this->input('roles') : [],
                is_string(...),
            ));

            if ($roles !== [] && ! app(RoleGrantService::class)->canGrantRoles($actor, $roles)) {
                $validator->errors()->add('roles', __('You cannot assign roles you cannot grant.'));
            }

            $organisationId = app(SessionPerimeterService::class)->personPrincipal($actor)?->organisation_id;
            $companyId = $this->input('company_id');
            $productId = $this->input('product_id');

            if (is_string($companyId) && $companyId !== '' && $organisationId !== null) {
                $belongs = Company::query()
                    ->whereKey($companyId)
                    ->where('organisation_id', $organisationId)
                    ->exists();

                if (! $belongs) {
                    $validator->errors()->add('company_id', __('The selected company is invalid.'));
                }
            }

            if (is_string($productId) && $productId !== '' && $organisationId !== null) {
                $belongs = Product::query()
                    ->whereKey($productId)
                    ->whereHas('company', fn ($query) => $query->where('organisation_id', $organisationId))
                    ->exists();

                if (! $belongs) {
                    $validator->errors()->add('product_id', __('The selected product is invalid.'));
                }
            }
        });
    }
}
