<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\ResolvedGitAuthData;
use App\Data\TestGitCredentialConnectionData;
use App\Enums\GitCredentialKindEnum;
use App\Enums\GitRemoteAuthFailureEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\GitRemoteAuthException;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Ssrf\UnsafeUrlException;
use Qiick\Outbound\Ssrf\UrlGuardOptions;
use RuntimeException;
use Throwable;

/**
 * Probes a repository with a candidate secret via ls-remote. Never persists the secret (#496).
 *
 * @return array{status: 'ok'|string, message: string}
 */
final class TestGitCredentialConnectionService
{
    private const int SOURCE_CHECK_TIMEOUT_SECONDS = 5;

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
        } catch (InvalidArgumentException $exception) {
            return [
                'status' => GitRemoteAuthFailureEnum::Unreachable->value,
                'message' => $exception->getMessage(),
            ];
        }

        if (strtolower($remote['host']) !== $data->host) {
            return [
                'status' => GitRemoteAuthFailureEnum::NotVisible->value,
                'message' => 'The repository host does not match the credential host.',
            ];
        }

        $username = match ($data->kind) {
            GitCredentialKindEnum::UsernameToken => (string) $data->username,
            GitCredentialKindEnum::GithubFineGrained, GitCredentialKindEnum::HttpsToken => 'x-access-token',
        };

        if ($data->kind === GitCredentialKindEnum::UsernameToken && ($data->username === null || $data->username === '')) {
            return [
                'status' => GitRemoteAuthFailureEnum::AuthFailed->value,
                'message' => 'Username and token credentials require a username.',
            ];
        }

        $timeout = min(30, max(5, Config::integer('instituta.ingest.git_timeout_seconds')));

        return $this->probe($remote, new ResolvedGitAuthData(username: $username, password: $data->secret), $timeout);
    }

    /**
     * The GitHub provider requires authentication. Other HTTPS Git sources can be public.
     * An unreachable host gives no evidence that a selected credential would help.
     */
    public function requiresCredential(SourceProviderEnum $provider, string $remoteUrl): bool
    {
        $remote = $this->gitSources->validateRemote($remoteUrl);
        $auth = null;
        if ($provider === SourceProviderEnum::Github && $remote['host'] === 'github.com') {
            $auth = app(ResolveGitAuthService::class)->githubFallback();
            if ($auth === null) {
                return true;
            }
        }

        $result = $this->probe($remote, $auth, self::SOURCE_CHECK_TIMEOUT_SECONDS);

        return in_array($result['status'], [
            GitRemoteAuthFailureEnum::AuthFailed->value,
            GitRemoteAuthFailureEnum::WrongScope->value,
            GitRemoteAuthFailureEnum::Expired->value,
            GitRemoteAuthFailureEnum::NotVisible->value,
        ], true);
    }

    /**
     * @param  array{url: string, host: string, port: int}  $remote
     * @return array{status: string, message: string}
     */
    private function probe(array $remote, ?ResolvedGitAuthData $auth, int $timeout): array
    {
        try {
            $destination = app(RemoteUrlGuard::class)->authorize($remote['url'], new UrlGuardOptions(
                httpsOnly: true,
                allowPrivateHosts: false,
                enforceHostAllowlist: true,
                hostAllowlist: [$remote['host']],
            ));
        } catch (UnsafeUrlException $exception) {
            return [
                'status' => GitRemoteAuthFailureEnum::Unreachable->value,
                'message' => 'Git source destination refused: '.$exception->reason(),
            ];
        }

        $limit = max(1, Config::integer('instituta.ingest.git_max_mib')) * 1024 * 1024;
        $scratch = storage_path('app/instituta/git-credential-tests/'.Str::uuid7()->toString());
        File::ensureDirectoryExists($scratch);

        try {
            $environment = $this->gitSources->environment();
            $environment['HOME'] = $scratch;
            $this->gitSources->requireCurloptResolveSupport($scratch, $environment, $limit);

            $authTransport = [];
            if ($auth !== null) {
                [$environment, $authTransport] = $this->authEnvironment->apply(
                    $environment,
                    $auth,
                    $remote['host'],
                    $remote['port'],
                );
            }

            $address = $destination->pinnedAddress;
            $curlAddress = str_contains($address, ':') ? '['.$address.']' : $address;
            $arguments = [
                '-c', 'http.curloptResolve='.$destination->host.':'.$destination->port.':'.$curlAddress,
                '-c', 'http.followRedirects=false',
                '-c', 'http.proxy=',
                '-c', 'http.sslVerify=true',
                ...$authTransport,
                'ls-remote', '--', $remote['url'], 'HEAD',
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
                ?? ($auth === null ? GitRemoteAuthFailureEnum::Unreachable : GitRemoteAuthFailureEnum::AuthFailed);

            return [
                'status' => $failure->value,
                'message' => $failure->safeMessage(),
            ];
        } catch (GitRemoteAuthException $exception) {
            return [
                'status' => $exception->failure->value,
                'message' => $exception->getMessage(),
            ];
        } catch (RuntimeException $exception) {
            return [
                'status' => GitRemoteAuthFailureEnum::Unreachable->value,
                'message' => $exception->getMessage(),
            ];
        } catch (Throwable) {
            return [
                'status' => GitRemoteAuthFailureEnum::Unreachable->value,
                'message' => 'The connection test failed unexpectedly.',
            ];
        } finally {
            File::deleteDirectory($scratch);
        }
    }
}
