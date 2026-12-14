<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

use App\Services\SettingsRepositoryService;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\Arr;
use Illuminate\Support\Env;
use RuntimeException;

/** Allows maintenance to carry retired switches over while keeping ordinary boots closed. */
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
        $variables = self::presentVariables();

        if (! in_array($command, ['instituta:upgrade', 'config:clear'], true)) {
            if ($variables !== []) {
                throw new RuntimeException(
                    'Found retired environment variables '.implode(', ', $variables).'. '
                    .'Run php artisan instituta:upgrade --force with them still set to save and audit the opt-outs, then remove them. '
                    .'If the values were already removed, restore the off values for the upgrade or save the off choices on the previous build.',
                );
            }

            return;
        }

        $config = $app->make(Repository::class);

        if ($app->configurationIsCached()) {
            $published = $config->array('mcp-oauth', []);
            Arr::forget($published, ['enabled', 'cimd.enabled']);
            $config->set('mcp-oauth', $published);
        }

        if ($variables === []) {
            return;
        }

        // Keep OAuth closed during maintenance and hide the switches only while the package registers.
        // Restore the original inputs so the upgrade and its fresh worker can read them.
        $config->set('mcp-oauth.mcp_enabled', false);
        $environmentValues = array_intersect_key($_ENV, array_flip($variables));
        $serverValues = array_intersect_key($_SERVER, array_flip($variables));
        $processValues = [];

        foreach ($variables as $variable) {
            $processValues[$variable] = getenv($variable);
            unset($_ENV[$variable], $_SERVER[$variable]);
            putenv($variable);
        }

        $app->afterBootstrapping(RegisterProviders::class, static function () use ($processValues, $environmentValues, $serverValues): void {
            $_ENV = array_replace($_ENV, $environmentValues);
            $_SERVER = array_replace($_SERVER, $serverValues);

            foreach ($processValues as $variable => $value) {
                if ($value !== false) {
                    putenv($variable.'='.$value);
                }
            }
        });
    }
}
