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
use Qiick\Outbound\Ssrf\UnsafeUrlException;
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

    private const int PROBE_OUTPUT_LIMIT_BYTES = 256 * 1024;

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
        $result = $this->check($data->remoteUrl, $data);

        return ['status' => $result['status'], 'message' => $result['message']];
    }

    /**
     * The wizard also reads the symbolic HEAD and inspects a bounded, disposable tree.
     *
     * @return array{status: string, message: string, ref?: string, files?: list<string>, manifest?: string|null}
     */
    public function check(string $remoteUrl, ?TestGitCredentialConnectionData $data = null, bool $shouldInspect = false, ?string $ref = null, ?string $path = null): array
    {
        try {
            $remote = $this->gitSources->validateRemote($remoteUrl);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                'remote_url' => __('git-credentials.test.approved_url'),
            ]);
        }

        if ($data !== null && $remote['host'] !== $data->host) {
            throw ValidationException::withMessages([
                'remote_url' => __('git-credentials.test.matching_host'),
            ]);
        }

        $username = match ($data?->kind) {
            GitCredentialKindEnum::UsernameToken => (string) $data->username,
            GitCredentialKindEnum::GithubFineGrained, GitCredentialKindEnum::HttpsToken => 'x-access-token',
            null => null,
        };

        $timeout = min(30, max(5, Config::integer('instituta.ingest.git_timeout_seconds')));
        $auth = $data === null || $username === null ? null : new ResolvedGitAuthData(username: $username, password: $data->secret);

        try {
            return $this->probe($remote, $auth, $timeout, $shouldInspect, $ref, $path);
        } catch (UnsafeUrlException) {
            throw ValidationException::withMessages([
                'remote_url' => __('git-credentials.test.approved_url'),
            ]);
        }
    }

    /**
     * Check anonymous access before registering a source without a linked credential.
     * An unreachable host gives no evidence about whether the repository is private.
     */
    public function requiresCredential(string $remoteUrl): bool
    {
        $remote = $this->gitSources->validateRemote($remoteUrl);
        try {
            $result = $this->probe($remote, null, self::SOURCE_CHECK_TIMEOUT_SECONDS);
        } catch (UnsafeUrlException) {
            return false;
        }

        return in_array($result['status'], [
            GitRemoteAuthFailureEnum::AuthFailed->value,
            GitRemoteAuthFailureEnum::WrongScope->value,
            GitRemoteAuthFailureEnum::Expired->value,
            GitRemoteAuthFailureEnum::NotVisible->value,
        ], true);
    }

    /**
     * @param  array{url: string, host: string, port: int}  $remote
     * @return array{status: string, message: string, ref?: string, files?: list<string>, manifest?: string|null}
     */
    private function probe(array $remote, ?ResolvedGitAuthData $auth, int $timeout, bool $shouldInspect = false, ?string $ref = null, ?string $path = null): array
    {
        $transport = $this->gitSources->pinnedHttpOptions($remote);
        $limit = max(1, Config::integer('instituta.ingest.git_max_mib')) * 1024 * 1024;
        $scratch = storage_path('app/instituta/git-credential-tests/'.Str::uuid7()->toString());

        try {
            File::ensureDirectoryExists($scratch);
            $environment = $this->gitSources->environment();
            $environment['HOME'] = $scratch;
            $environment['GIT_CEILING_DIRECTORIES'] = dirname($scratch);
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

            $arguments = [
                ...$transport,
                ...$authTransport,
                'ls-remote', ...($shouldInspect ? ['--symref'] : []), '--', $remote['url'], 'HEAD',
            ];

            $command = [
                '/bin/sh', '-c', 'ulimit -f "$1" || exit 1; shift; exec "$@"', 'instituta-git-test',
                (string) max(1, intdiv($limit, 512)), 'git',
                '-c', 'core.hooksPath=/dev/null',
                ...$arguments,
            ];

            try {
                $outputBytes = 0;
                $result = Process::path($scratch)->env($environment)->timeout($timeout)
                    ->run($command, static function (string $type, string $output) use (&$outputBytes): void {
                        $outputBytes += strlen($output);
                        if ($outputBytes > self::PROBE_OUTPUT_LIMIT_BYTES) {
                            throw new RuntimeException('Git connection metadata exceeds the probe output limit.');
                        }
                    });
            } catch (ProcessTimedOutException) {
                return [
                    'status' => GitRemoteAuthFailureEnum::Unreachable->value,
                    'message' => 'The connection test timed out.',
                ];
            }

            if ($result->successful()) {
                $metadata = [];
                if ($shouldInspect) {
                    preg_match('/^ref: refs\/heads\/(.+)\tHEAD$/m', $result->output(), $matches);
                    $reference = $ref ?? $matches[1] ?? 'HEAD';
                    $metadata = [
                        'ref' => $reference,
                        ...$this->gitSources->inspectTree($scratch, $remote['url'], $reference, $path, [...$transport, ...$authTransport], $environment, $timeout, $limit),
                    ];
                }

                return [
                    'status' => 'ok',
                    'message' => 'Connection succeeded. The credential can read this repository.',
                    ...$metadata,
                ];
            }

            $failure = $this->classifier->fromProcessOutput($result->errorOutput(), $result->output())
                ?? ($auth === null ? GitRemoteAuthFailureEnum::Unreachable : GitRemoteAuthFailureEnum::AuthFailed);

            return [
                'status' => $failure->value,
                'message' => $failure->safeMessage(),
            ];
        } catch (ValidationException $exception) {
            throw $exception;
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
