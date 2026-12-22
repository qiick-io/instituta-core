<?php

declare(strict_types=1);

namespace App\Services;

use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Ssrf\UrlGuardOptions;
use RuntimeException;

/**
 * Keep the installer on the public npm registry and the checked-in dependency lock.
 */
final readonly class NpmRegistryEgressService
{
    private const string REGISTRY_HOST = 'registry.npmjs.org';

    private const string REGISTRY_URL = 'https://'.self::REGISTRY_HOST.'/';

    public function __construct(private RemoteUrlGuard $guard) {}

    /** @return list<string> */
    public function installCommand(string $lockfile): array
    {
        $lock = json_decode($lockfile, true);
        $packages = is_array($lock) ? ($lock['packages'] ?? null) : null;

        if (! is_array($packages) || ($lock['lockfileVersion'] ?? null) !== 3 || ! isset($packages[''])) {
            throw new RuntimeException('The installer requires a version 3 npm lockfile.');
        }

        foreach ($packages as $packagePath => $package) {
            if ($packagePath === '' || (is_array($package) && ($package['inBundle'] ?? false) === true && ! isset($package['resolved']))) {
                continue;
            }

            $resolved = $package['resolved'] ?? null;
            if (! is_string($resolved) || ! str_starts_with($resolved, self::REGISTRY_URL)) {
                throw new RuntimeException('The npm lock contains a dependency outside the allowed registry.');
            }
        }

        $this->guard->authorize(self::REGISTRY_URL, new UrlGuardOptions(
            httpsOnly: true,
            allowPrivateHosts: false,
            enforceHostAllowlist: true,
            hostAllowlist: [self::REGISTRY_HOST],
        ));

        return [
            'npm', 'ci', '--registry='.self::REGISTRY_URL, '--ignore-scripts', '--no-audit', '--no-fund',
            // npm refuses to load the same path for both config levels.
            '--strict-ssl=true', '--no-update-notifier', '--userconfig=/dev/null', '--globalconfig=/dev/null/.npmrc',
        ];
    }

    /** @return array<string, false> */
    public function environment(): array
    {
        $environment = [];

        foreach (array_keys(getenv() + $_SERVER + $_ENV) as $key) {
            if (is_string($key) && (str_starts_with(strtolower($key), 'npm_config_')
                || str_ends_with(strtolower($key), '_proxy')
                || in_array($key, ['NODE_OPTIONS', 'NODE_TLS_REJECT_UNAUTHORIZED'], true))) {
                $environment[$key] = false;
            }
        }

        return $environment;
    }
}
