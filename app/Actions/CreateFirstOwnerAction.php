<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\FirstOwnerData;
use App\Data\ProvisionedFirstOwnerData;
use App\Services\SetupTokenService;

/** Provisions the first browser owner only after atomically claiming a setup link. */
class CreateFirstOwnerAction
{
    public function __construct(
        private readonly SetupTokenService $setupTokens,
        private readonly ProvisionFirstOwnerAction $provisionOwner,
        private readonly SyncPermissionsAction $syncPermissions,
    ) {}

    public function execute(#[\SensitiveParameter] FirstOwnerData $owner, #[\SensitiveParameter] string $token): ?ProvisionedFirstOwnerData
    {
        return $this->setupTokens->claim(function () use ($owner): ProvisionedFirstOwnerData {
            $this->syncPermissions->execute(shouldGenerateTypeScript: false);

            return $this->provisionOwner->execute($owner);
        }, $token);
    }
}
