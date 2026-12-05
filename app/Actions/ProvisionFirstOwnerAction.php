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
use App\Services\Authorization\InstanceSuperAdminGroupService;
use App\Services\SetupTokenService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Creates the first organisation and the owner with both brain and instance access. */
class ProvisionFirstOwnerAction
{
    public function __construct(
        private readonly GrantOrganisationAccessAction $grantOrganisationAccess,
        private readonly InstanceSuperAdminGroupService $instanceSuperAdmins,
    ) {}

    /** Runs inside the first-owner transaction held by {@see SetupTokenService}. */
    public function execute(#[\SensitiveParameter] FirstOwnerData $owner): ProvisionedFirstOwnerData
    {
        $organisation = Organisation::query()->create([
            'slug' => $owner->organisationSlug,
            'name' => $owner->organisationName,
        ]);
        // Own company is required for the agency model (own vs client). Keep its name
        // distinct from the organisation so the scope switcher never lists two identical labels.
        $companyName = $this->distinctOwnCompanyName(
            $owner->organisationName,
            $owner->companyName,
        );
        $company = Company::query()->create([
            'organisation_id' => $organisation->id,
            'slug' => Str::slug($companyName).'-own',
            'name' => $companyName,
            'kind' => CompanyKindEnum::Own,
        ]);
        $user = User::query()->create([
            'first_name' => $owner->firstName,
            'last_name' => $owner->lastName,
            'email' => $owner->email,
            'password' => Hash::make($owner->password),
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        $principal = $this->grantOrganisationAccess->execute($user, $organisation, RoleEnum::Owner);
        $this->instanceSuperAdmins->grant($user);

        return new ProvisionedFirstOwnerData($organisation, $company, $user, $principal);
    }

    /**
     * Own company stays; when its display name matches the organisation, append a stable suffix.
     */
    private function distinctOwnCompanyName(string $organisationName, string $companyName): string
    {
        if (strcasecmp(trim($organisationName), trim($companyName)) !== 0) {
            return $companyName;
        }

        return trim($organisationName).' (own)';
    }
}
