<?php

declare(strict_types=1);

namespace App\Actions;

use App\Services\ActivityEventLoggerService;
use App\Services\SettingsRepositoryService;
use Illuminate\Support\Facades\DB;
use Qiick\Settings\Contracts\SettingsContract;

/** Commits each carried-over opt-out with its audit entry before the old switch is removed. */
final readonly class PreserveLegacyMcpOAuthOptOutsAction
{
    public function __construct(private SettingsContract $settings, private ActivityEventLoggerService $audit) {}

    /** @param array<string, string> $optOuts Setting key to retired environment variable. */
    public function execute(array $optOuts): void
    {
        if ($optOuts === []) {
            return;
        }

        DB::transaction(function () use ($optOuts): void {
            $revision = $this->settings->revision(SettingsRepositoryService::GROUP_APP);
            $currentSettings = $this->settings->all(SettingsRepositoryService::GROUP_APP);
            $changes = array_filter($optOuts, static fn (string $key): bool => ($currentSettings[$key] ?? null) !== false, ARRAY_FILTER_USE_KEY);

            if ($changes === []) {
                return;
            }

            $this->settings->set(array_fill_keys(array_keys($changes), false), expectedRevision: $revision);

            foreach ($changes as $key => $variable) {
                $isOAuthSwitch = $key === SettingsRepositoryService::MCP_OAUTH_ALLOWED;
                $this->audit->logDurably(
                    'settings',
                    $isOAuthSwitch ? 'mcp_oauth_disabled' : 'mcp_cimd_disabled',
                    $isOAuthSwitch ? 'Preserved legacy OAuth opt-out' : 'Preserved legacy Client ID Metadata Documents opt-out',
                    properties: ['source' => 'upgrade', 'legacy_variable' => $variable],
                );
            }
        }, attempts: 3);
    }
}
