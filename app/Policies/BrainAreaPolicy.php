<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Services\BrainClientsService;

/** Areas are structure of the organisation, like its clients: only its owner creates and renames them. */
final class BrainAreaPolicy
{
    public function __construct(private readonly BrainClientsService $clients) {}

    public function manage(User $user, string $organisationId): bool
    {
        return $this->clients->ownerOrganisationIdFor($user) === $organisationId;
    }
}
