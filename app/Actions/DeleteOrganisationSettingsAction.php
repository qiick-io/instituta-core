<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Organisation;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use Qiick\Settings\Actions\DeleteOrganisationSettingsAction as DeletePackageOrganisationSettingsAction;

/** Erases and audits organisation-owned settings inside the organisation deletion transaction. */
final readonly class DeleteOrganisationSettingsAction
{
    public function __construct(
        private DeletePackageOrganisationSettingsAction $deleteSettings,
        private ActivityEventLoggerService $audit,
    ) {}

    public function execute(Organisation $organisation, ?User $actor): void
    {
        $deleted = $this->deleteSettings->execute($organisation->id);
        $this->audit->logDurably(
            'settings',
            'organisation_settings_deleted',
            'Organisation settings deleted',
            causer: $actor,
            properties: ['organisation_id' => $organisation->id, 'deleted_count' => $deleted],
        );
    }
}
