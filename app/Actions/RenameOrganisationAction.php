<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Organisation;

/** Changes the organisation display name without changing its slug or access grants. */
final class RenameOrganisationAction
{
    public function execute(Organisation $organisation, string $name): void
    {
        $organisation->update(['name' => $name]);
    }
}
