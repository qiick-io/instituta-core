<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\SettingsRepositoryService;
use Illuminate\Support\Facades\DB;

/** Saves the assistant switch and its audit entry together, so no change goes unrecorded. */
final readonly class UpdateAiAssistantSettingAction
{
    public function __construct(
        private SettingsRepositoryService $settings,
        private ActivityEventLoggerService $audit,
    ) {}

    public function execute(bool $isEnabled, User $administrator): void
    {
        DB::transaction(function () use ($isEnabled, $administrator): void {
            $this->settings->save([SettingsRepositoryService::AI_ASSISTANT_ENABLED => $isEnabled]);
            $this->audit->logDurably(
                'settings',
                $isEnabled ? 'ai_assistant_enabled' : 'ai_assistant_disabled',
                $isEnabled ? 'In-app assistant enabled' : 'In-app assistant disabled',
                causer: $administrator,
            );
        });
    }
}
