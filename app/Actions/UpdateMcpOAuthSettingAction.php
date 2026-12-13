<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\McpOAuthSettingsData;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\SettingsRepositoryService;
use Illuminate\Support\Facades\DB;
use Qiick\McpOAuth\Actions\SwitchMcpOAuthAction;

/** Commits the instance setting and its audit event in the package switch transaction. */
final readonly class UpdateMcpOAuthSettingAction
{
    public function __construct(
        private SwitchMcpOAuthAction $switch,
        private SettingsRepositoryService $settings,
        private ActivityEventLoggerService $audit,
    ) {}

    public function execute(McpOAuthSettingsData $selection, User $administrator): void
    {
        $this->switch->execute($selection->isAllowed, $administrator, function (bool $isAllowed) use ($administrator): void {
            $this->settings->save([SettingsRepositoryService::MCP_OAUTH_ALLOWED => $isAllowed]);
            $this->audit->logDurably(
                'settings',
                $isAllowed ? 'mcp_oauth_enabled' : 'mcp_oauth_disabled',
                $isAllowed ? 'AI client OAuth connections enabled' : 'AI client OAuth connections disabled',
                causer: $administrator,
            );
        });
    }

    /** Keep an existing opt-out and attribute the change to the upgrade. */
    public function preserveLegacyCimdOptOut(): void
    {
        DB::transaction(function (): void {
            if ($this->settings->seedLegacyCimdOptOut()) {
                $this->audit->logDurably(
                    'settings',
                    'mcp_cimd_disabled',
                    'Preserved legacy Client ID Metadata Documents opt-out',
                    properties: ['source' => 'upgrade'],
                );
            }
        });
    }

    public function updateCimd(bool $isAllowed, User $administrator): void
    {
        DB::transaction(function () use ($isAllowed, $administrator): void {
            $this->audit->logDurably(
                'settings',
                $isAllowed ? 'mcp_cimd_enabled' : 'mcp_cimd_disabled',
                $isAllowed ? 'Client ID Metadata Documents enabled' : 'Client ID Metadata Documents disabled',
                causer: $administrator,
            );
            $this->settings->save([SettingsRepositoryService::MCP_CIMD_ALLOWED => $isAllowed]);
        });
    }
}
