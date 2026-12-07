<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\McpOAuthSettingsData;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\SettingsRepositoryService;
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
            $this->audit->log(
                'settings',
                $isAllowed ? 'mcp_oauth_enabled' : 'mcp_oauth_disabled',
                $isAllowed ? 'AI client OAuth connections enabled' : 'AI client OAuth connections disabled',
                causer: $administrator,
            );
        });
    }
}
