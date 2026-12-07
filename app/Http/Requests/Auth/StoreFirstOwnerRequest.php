<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Data\FirstOwnerData;
use App\Models\Organisation;
use App\Services\SetupTokenService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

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
            'password' => ['required', 'string', 'confirmed', Password::default()],
        ];
    }

    public function owner(): FirstOwnerData
    {
        $organisationName = $this->string('organisation_name')->toString();

        return new FirstOwnerData(
            organisationName: $organisationName,
            organisationSlug: $this->string('organisation_slug')->toString(),
            // Same display name as the organisation; the "Your company" type label distinguishes it.
            companyName: $organisationName,
            firstName: $this->string('first_name')->toString(),
            lastName: $this->filled('last_name') ? $this->string('last_name')->toString() : null,
            email: $this->string('email')->toString(),
            password: $this->string('password')->toString(),
        );
    }
}
