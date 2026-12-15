<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

use App\Services\SettingsRepositoryService;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Arr;
use Illuminate\Support\Env;
use Qiick\McpOAuth\RetiredEnvironmentGuard;

/** Carries legacy opt-outs into durable product settings. */
final class LegacyMcpOAuthEnvironmentService
{
    private const array SWITCHES = [
        'MCP_OAUTH_ENABLED' => SettingsRepositoryService::MCP_OAUTH_ALLOWED,
        'MCP_OAUTH_CIMD_ENABLED' => SettingsRepositoryService::MCP_CIMD_ALLOWED,
    ];

    /** @return list<string> */
    public static function presentVariables(): array
    {
        return array_values(array_filter(array_keys(self::SWITCHES), Env::getRepository()->has(...)));
    }

    /** @return array<string, string> Setting key to the retired variable that kept it off. */
    public static function optOuts(): array
    {
        $optOuts = [];

        foreach (self::presentVariables() as $variable) {
            if (filter_var(Env::get($variable), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== true) {
                $optOuts[self::SWITCHES[$variable]] = $variable;
            }
        }

        return $optOuts;
    }

    /** Runs after Laravel has selected the environment file and before package config loads. */
    public static function prepare(Application $app, ?string $command): void
    {
        RetiredEnvironmentGuard::allowCommands('instituta:record-build', 'wayfinder:generate');

        if (! in_array($command, ['instituta:upgrade', 'config:clear'], true) || ! $app->configurationIsCached()) {
            return;
        }

        // Let the clear-first upgrade boot even when an older cache has retired config keys.
        $config = $app->make(Repository::class);
        $published = $config->array('mcp-oauth', []);
        Arr::forget($published, ['enabled', 'cimd.enabled']);
        $config->set('mcp-oauth', $published);
    }
}
