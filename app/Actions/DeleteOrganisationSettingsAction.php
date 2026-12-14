<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Organisation;
use App\Models\User;
use App\Services\ActivityEventLoggerService;

/** Erases and audits organisation-owned settings inside the organisation deletion transaction. */
final readonly class DeleteOrganisationSettingsAction
{
    public function __construct(private ActivityEventLoggerService $audit) {}

    public function execute(Organisation $organisation, ?User $actor): void
    {
        // shortcut: the Settings RC has no organisation deletion action; switch to its public API when tagged.
        $connection = $organisation->getConnection();
        $deleted = $connection->table('settings')->where('organisation_id', $organisation->id)->delete();
        $this->audit->logDurably(
            'settings',
            'organisation_settings_deleted',
            'Organisation settings deleted',
            causer: $actor,
            properties: ['organisation_id' => $organisation->id, 'deleted_count' => $deleted],
        );
    }
}
