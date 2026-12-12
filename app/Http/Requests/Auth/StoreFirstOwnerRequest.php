<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Data\FirstOwnerData;
use App\Models\Organisation;
use App\Models\User;
use App\Services\SetupTokenService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Qiick\Access\Passwords\PasswordPolicyService;

/** Applies the instance password policy and authenticates the initial owner claim. */
class StoreFirstOwnerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(SetupTokenService::class)->isValid($this->input('setup_token'));
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('organisation_name') ?? app(SetupTokenService::class)->defaultOrganisationName();
        $slug = is_string($name) ? Str::slug($name) : '';

        $this->merge([
            'organisation_name' => $name,
            'organisation_slug' => $slug === '' ? 'first-organisation' : Str::limit($slug, 255, ''),
        ]);
    }

    /** @return array<string, list<Password|string>> */
    public function rules(): array
    {
        return [
            'setup_token' => ['required', 'string', 'size:48'],
            'organisation_name' => ['nullable', 'string', 'max:255'],
            'organisation_slug' => ['required', 'string', 'max:255', 'unique:'.Organisation::class.',slug'],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', app(PasswordPolicyService::class)->forAccount(User::passwordOwner($this->input('first_name'), $this->input('last_name'), $this->input('email')))],
        ];
    }

    public function owner(): FirstOwnerData
    {
        $organisationName = $this->input('organisation_name');

        return new FirstOwnerData(
            organisationName: $organisationName,
            organisationSlug: $this->input('organisation_slug'),
            // Same display name as the organisation; the "Your company" type label distinguishes it.
            companyName: $organisationName,
            firstName: $this->input('first_name'),
            lastName: $this->filled('last_name') ? $this->input('last_name') : null,
            email: $this->input('email'),
            password: $this->input('password'),
        );
    }
}
