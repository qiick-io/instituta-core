<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\ResolvedGitAuthData;
use App\Data\TestGitCredentialConnectionData;
use App\Enums\GitCredentialKindEnum;
use App\Enums\GitRemoteAuthFailureEnum;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Ssrf\UnsafeUrlException;
use Qiick\Outbound\Ssrf\UrlGuardOptions;
use Throwable;

/**
 * Probes a repository with a candidate secret via ls-remote. Never persists the secret (#496).
 *
 * @return array{status: 'ok'|string, message: string}
 */
final class TestGitCredentialConnectionService
{
    public function __construct(
        private readonly GitSourceSyncService $gitSources = new GitSourceSyncService,
        private readonly ClassifyGitRemoteAuthFailureService $classifier = new ClassifyGitRemoteAuthFailureService,
        private readonly GitCredentialAuthEnvironmentService $authEnvironment = new GitCredentialAuthEnvironmentService,
    ) {}

    /**
     * @return array{status: string, message: string}
     */
    public function execute(TestGitCredentialConnectionData $data): array
    {
        try {
            $remote = $this->gitSources->validateRemote($data->remoteUrl);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                'remote_url' => __('git-credentials.test.approved_url'),
            ]);
        }

        if (strtolower($remote['host']) !== $data->host) {
            throw ValidationException::withMessages([
                'remote_url' => __('git-credentials.test.matching_host'),
            ]);
        }

        try {
            $destination = app(RemoteUrlGuard::class)->authorize($remote['url'], new UrlGuardOptions(
                httpsOnly: true,
                allowPrivateHosts: false,
                enforceHostAllowlist: true,
                hostAllowlist: [$remote['host']],
            ));
        } catch (UnsafeUrlException) {
            throw ValidationException::withMessages([
                'remote_url' => __('git-credentials.test.approved_url'),
            ]);
        }

        $username = match ($data->kind) {
            GitCredentialKindEnum::UsernameToken => (string) $data->username,
            GitCredentialKindEnum::GithubFineGrained, GitCredentialKindEnum::HttpsToken => 'x-access-token',
        };

        $auth = new ResolvedGitAuthData(username: $username, password: $data->secret);
        $timeout = min(30, max(5, Config::integer('instituta.ingest.git_timeout_seconds')));
        $limit = max(1, Config::integer('instituta.ingest.git_max_mib')) * 1024 * 1024;
        $scratch = storage_path('app/instituta/git-credential-tests/'.Str::uuid7()->toString());

        try {
            File::ensureDirectoryExists($scratch);
            $environment = $this->gitSources->environment();
            $environment['HOME'] = $scratch;
            $this->gitSources->requireCurloptResolveSupport($scratch, $environment, $limit);

            [$environment, $authTransport] = $this->authEnvironment->apply(
                $environment,
                $auth,
                $remote['host'],
                $remote['port'],
            );

            $address = $destination->pinnedAddress;
            $curlAddress = str_contains($address, ':') ? '['.$address.']' : $address;
            $arguments = [
                '-c', 'http.curloptResolve='.$destination->host.':'.$destination->port.':'.$curlAddress,
                '-c', 'http.followRedirects=false',
                '-c', 'http.proxy=',
                '-c', 'http.sslVerify=true',
                ...$authTransport,
                'ls-remote', '--heads', '--', $remote['url'],
            ];

            $command = [
                '/bin/sh', '-c', 'ulimit -f "$1" || exit 1; shift; exec "$@"', 'instituta-git-test',
                (string) max(1, intdiv($limit, 512)), 'git',
                '-c', 'core.hooksPath=/dev/null',
                ...$arguments,
            ];

            try {
                $result = Process::path($scratch)->env($environment)->timeout($timeout)->run($command);
            } catch (ProcessTimedOutException) {
                return [
                    'status' => GitRemoteAuthFailureEnum::Unreachable->value,
                    'message' => 'The connection test timed out.',
                ];
            }

            if ($result->successful()) {
                return [
                    'status' => 'ok',
                    'message' => 'Connection succeeded. The credential can read this repository.',
                ];
            }

            $failure = $this->classifier->fromProcessOutput($result->errorOutput(), $result->output())
                ?? GitRemoteAuthFailureEnum::AuthFailed;

            return [
                'status' => $failure->value,
                'message' => $failure->safeMessage(),
            ];
        } catch (Throwable) {
            return [
                'status' => 'unavailable',
                'message' => 'The connection test could not run. Try again.',
            ];
        } finally {
            File::deleteDirectory($scratch);
        }
    }
}
