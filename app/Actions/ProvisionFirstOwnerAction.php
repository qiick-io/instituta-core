<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\RoleEnum;
use App\Data\FirstOwnerData;
use App\Data\ProvisionedFirstOwnerData;
use App\Enums\CompanyKindEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\User;
use App\Services\SetupTokenService;
use Illuminate\Support\Str;
use Qiick\Access\Groups\BootstrapInstanceSuperAdminAction;
use Qiick\Access\Passwords\PasswordPolicyService;

/** Creates the first organisation and the owner with both brain and instance access. */
class ProvisionFirstOwnerAction
{
    public function __construct(
        private readonly GrantOrganisationAccessAction $grantOrganisationAccess,
        private readonly BootstrapInstanceSuperAdminAction $bootstrapSuperAdmin,
        private readonly PasswordPolicyService $passwords,
        private readonly ProvisionNativeSourceAction $nativeSource,
    ) {}

    /** Runs inside the first-owner transaction held by {@see SetupTokenService}. */
    public function execute(#[\SensitiveParameter] FirstOwnerData $owner): ProvisionedFirstOwnerData
    {
        $organisation = Organisation::query()->create([
            'slug' => $owner->organisationSlug,
            'name' => $owner->organisationName,
        ]);
        $company = Company::query()->create([
            'organisation_id' => $organisation->id,
            'slug' => Str::slug($owner->companyName).'-own',
            'name' => $owner->companyName,
            'kind' => CompanyKindEnum::Own,
        ]);
        $user = User::query()->create([
            'first_name' => $owner->firstName,
            'last_name' => $owner->lastName,
            'email' => $owner->email,
            'password' => $this->passwords->validatedHash($owner->password, User::passwordOwner($owner->firstName, $owner->lastName, $owner->email)),
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $this->nativeSource->execute($organisation, $user);
        $this->nativeSource->execute($company, $user);

        $principal = $this->grantOrganisationAccess->execute($user, $organisation, RoleEnum::Owner);
        $this->bootstrapSuperAdmin->execute($user);

        return new ProvisionedFirstOwnerData($organisation, $company, $user, $principal);
    }
}
