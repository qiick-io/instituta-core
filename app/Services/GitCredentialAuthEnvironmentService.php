<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\ResolvedGitAuthData;
use RuntimeException;

/**
 * Builds child-process env so Git can authenticate without the secret on argv (#492).
 */
final class GitCredentialAuthEnvironmentService
{
    /**
     * @param  array<string, string|false>  $environment
     * @return array{0: array<string, string|false>, 1: list<string>}
     */
    public function apply(array $environment, ResolvedGitAuthData $auth, string $host, int $port): array
    {
        $askpass = base_path('bin/git-askpass.sh');

        if (! is_file($askpass) || ! is_executable($askpass)) {
            throw new RuntimeException('Git askpass helper is missing or not executable.');
        }

        $environment['GIT_ASKPASS'] = $askpass;
        $environment['GIT_TERMINAL_PROMPT'] = '0';
        $environment['INSTITUTA_GIT_ASKPASS_USERNAME'] = $auth->username;
        $environment['INSTITUTA_GIT_ASKPASS_PASSWORD'] = $auth->password;

        // Prefer header auth for github.com so HTTPS does not prompt; askpass covers other hosts.
        $transport = [];

        if (strtolower($host) === 'github.com' && $port === 443) {
            $transport[] = '--config-env=http.https://github.com:443/.extraHeader=INSTITUTA_GIT_AUTH_HEADER';
            $environment['INSTITUTA_GIT_AUTH_HEADER'] = 'Authorization: Basic '.base64_encode($auth->username.':'.$auth->password);
        }

        return [$environment, $transport];
    }
}
