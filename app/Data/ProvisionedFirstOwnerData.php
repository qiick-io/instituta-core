<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\Company;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\User;

/** Records provisioned together when the first owner claims the instance. */
readonly class ProvisionedFirstOwnerData
{
    public function __construct(
        public Organisation $organisation,
        public Company $company,
        public User $user,
        public Principal $principal,
    ) {}
}
