<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\GitRemoteAuthException;
use App\Models\Source;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Ssrf\UnsafeUrlException;
use Qiick\Outbound\Ssrf\UrlGuardOptions;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/** Keeps Git imports on approved HTTPS destinations and bounds each scratch mirror. */
final class GitSourceSyncService
{
    private const array INHERITED_CREDENTIAL_VARIABLES = [
        'SSH_AUTH_SOCK',
        'SSH_AGENT_PID',
        'NETRC',
        'GH_TOKEN',
        'GITHUB_TOKEN',
        'GH_ENTERPRISE_TOKEN',
        'GITHUB_ENTERPRISE_TOKEN',
        'INSTITUTA_GIT_AUTH_HEADER',
        'INSTITUTA_GITHUB_TOKEN',
    ];

    /** @return array{url: string, host: string, port: int} */
    public function validateRemote(?string $remote): array
    {
        $parts = $remote === null ? false : parse_url($remote);
        $host = strtolower($parts['host'] ?? '');
        $port = $parts['port'] ?? 443;
        $path = $parts['path'] ?? '';

        if ($remote === null || strlen($remote) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $remote) === 1
            || ($parts['scheme'] ?? null) !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || $path === '' || $path === '/'
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || preg_match('/\A(?:[a-z0-9-]+\.)+[a-z][a-z0-9-]*\z/D', $host) !== 1) {
            throw new InvalidArgumentException('Git and GitHub sources require an HTTPS repository URL without credentials, query or fragment.');
        }

        $allowedHosts = array_map(trim(...), explode(',', strtolower(Config::string('instituta.ingest.git_allowed_hosts'))));

        if (! in_array($host.':'.$port, $allowedHosts, true)) {
            throw new InvalidArgumentException('Git source host and port are not on the allowlist.');
        }

        // Use the identical host spelling in the transport URL, allowlist and DNS pin.
        return ['url' => 'https://'.$host.':'.$port.$path, 'host' => $host, 'port' => $port];
    }

    /**
     * Resolves the current source once and refreshes its disposable working copy.
     *
     * Auth uses GIT_ASKPASS / --config-env so the secret never reaches argv (#492).
     *
     * @return array{0: string, 1: string, 2: list<array{label: string, commit: string}>, 3: array<string, string>}
     */
    public function prepare(Source $source): array
    {
        $remote = $this->validateRemote($source->remote_url);
        $auth = app(ResolveGitAuthService::class)->forSource($source, $remote['host']);
        $timeout = Config::integer('instituta.ingest.git_timeout_seconds');
        $limitMiB = Config::integer('instituta.ingest.git_max_mib');

        if ($timeout < 1 || $timeout > 240 || $limitMiB < 1 || $limitMiB > 1024) {
            throw new RuntimeException('Git source limits must be 1–240 seconds and 1–1024 MiB.');
        }

        $limit = $limitMiB * 1024 * 1024;
        try {
            $transport = $this->pinnedHttpOptions($remote);
        } catch (UnsafeUrlException $exception) {
            throw new RuntimeException('Git source destination refused: '.$exception->reason());
        }

        $environment = $this->environment();
        $isAnonymousGithub = $auth === null && $remote['host'] === 'github.com';
        $mirror = storage_path('app/instituta/sources/'.$source->id);
        File::ensureDirectoryExists(dirname($mirror));
        $this->requireCurloptResolveSupport(dirname($mirror), $environment, $limit);

        array_push($transport,
            '-c', 'http.lowSpeedLimit=1024',
            '-c', 'http.lowSpeedTime=20',
            '-c', 'fetch.unpackLimit=1',
        );
        $networkEnvironment = $environment;

        if ($auth !== null) {
            [$networkEnvironment, $authTransport] = app(GitCredentialAuthEnvironmentService::class)
                ->apply($networkEnvironment, $auth, $remote['host'], $remote['port']);
            array_push($transport, ...$authTransport);

            if ($auth->credential !== null) {
                app(GitCredentialsService::class)->markUsed($auth->credential);
            }
        }

        try {
            $isExisting = is_dir($mirror.'/.git') && trim($this->git($mirror, ['config', '--local', '--get', 'remote.origin.url'], $environment, 10, $limit, canFail: true)) === $remote['url'];

            if ($isExisting) {
                $remaining = $limit - $this->assertMirrorSize($mirror.'/.git', $limit);
                $this->git(
                    $mirror,
                    [...$transport, 'fetch', '--quiet', '--no-auto-gc', '--no-recurse-submodules', '--tags', '--prune', '--', $remote['url'], 'HEAD', '+refs/heads/*:refs/remotes/origin/*'],
                    $networkEnvironment,
                    $timeout,
                    max(1, $remaining),
                    isNetworkOperation: true,
                    isAnonymousGithub: $isAnonymousGithub,
                );
            } else {
                File::deleteDirectory($mirror);
                $this->git(
                    dirname($mirror),
                    [...$transport, 'clone', '--quiet', '--no-checkout', '--no-recurse-submodules', '--', $remote['url'], $mirror],
                    $networkEnvironment,
                    $timeout,
                    $limit,
                    isNetworkOperation: true,
                    isAnonymousGithub: $isAnonymousGithub,
                );
            }

            $repositoryBytes = $this->assertMirrorSize($mirror.'/.git', $limit);
            $commit = $this->resolveCommit($mirror, $source->ref, $isExisting, $environment, $limit);

            $blobs = $this->checkoutBlobs($mirror, $commit, $limit - $repositoryBytes, $environment);
            $this->git($mirror, ['checkout', '--quiet', '--detach', $commit], $environment, min(30, $timeout), $limit, shouldDiscardOutput: true);
            $this->assertMirrorSize($mirror, $limit);

            $tags = $this->git($mirror, ['tag', '-l', '--format=%(refname:short)%09%(objectname)'], $environment, 10, $limit);
        } catch (Throwable $exception) {
            // Mirrors are scratch. Clear a partial update or an oversized tree before a retry.
            File::deleteDirectory($mirror);

            throw $exception;
        }

        $versions = [];

        foreach (explode("\n", trim($tags)) as $line) {
            $parts = explode("\t", $line, 2);

            if (count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') {
                $versions[] = ['label' => $parts[0], 'commit' => $parts[1]];
            }
        }

        return [$mirror, $commit, $versions === [] ? [['label' => 'HEAD', 'commit' => $commit]] : $versions, $blobs];
    }

    /**
     * Comparing path-to-blob maps naturally includes both ends of a rename. A non-ancestor or
     * missing commit has no usable change set, even if an old object still exists in the mirror.
     *
     * @return array<string, string>|null
     */
    public function ancestorBlobs(string $mirror, string $previous, string $commit): ?array
    {
        if (preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/', $previous) !== 1) {
            return null;
        }

        $environment = $this->environment();
        $limit = Config::integer('instituta.ingest.git_max_mib') * 1024 * 1024;
        $ancestor = trim($this->git($mirror, ['merge-base', $previous, $commit], $environment, 30, $limit, canFail: true));

        if ($ancestor !== $previous) {
            return null;
        }

        try {
            return $this->checkoutBlobs($mirror, $previous, $limit, $environment, shouldCheckSize: false);
        } catch (RuntimeException) {
            // The new checkout is valid even when the mirror cannot enumerate the old tree.
            return null;
        }
    }

    /**
     * Keep Git HTTPS operations on the same approved address without forwarding credentials.
     *
     * @param  array{url: string, host: string, port: int}  $remote
     * @return list<string>
     *
     * @throws UnsafeUrlException
     */
    public function pinnedHttpOptions(array $remote): array
    {
        $destination = app(RemoteUrlGuard::class)->authorize($remote['url'], new UrlGuardOptions(
            httpsOnly: true,
            allowPrivateHosts: false,
            enforceHostAllowlist: true,
            hostAllowlist: [$remote['host']],
        ));
        $address = $destination->pinnedAddress;
        $curlAddress = str_contains($address, ':') ? '['.$address.']' : $address;

        return [
            '-c', 'http.curloptResolve='.$destination->host.':'.$destination->port.':'.$curlAddress,
            '-c', 'http.followRedirects=false',
            '-c', 'http.proxy=',
            '-c', 'http.sslVerify=true',
        ];
    }

    /** @param array<string, string|false> $environment */
    private function resolveCommit(string $mirror, ?string $reference, bool $isExisting, array $environment, int $limit): string
    {
        if ($reference === null || $reference === '' || $reference === 'HEAD') {
            $candidates = [$isExisting ? 'FETCH_HEAD' : 'HEAD'];
        } elseif (str_starts_with($reference, 'refs/heads/')) {
            $candidates = ['refs/remotes/origin/'.substr($reference, strlen('refs/heads/'))];
        } else {
            // A short branch name resolves to its freshly fetched tracking ref ahead of a local branch.
            $candidates = ['refs/remotes/origin/'.$reference, $reference];
        }

        foreach ($candidates as $candidate) {
            $commit = trim($this->git($mirror, ['rev-parse', '--verify', '--quiet', '--end-of-options', $candidate.'^{commit}'], $environment, 10, $limit, canFail: true));

            if (preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/', $commit) === 1) {
                return $commit;
            }
        }

        throw new RuntimeException('Git source did not resolve to a commit.');
    }

    /**
     * @param  array<string, string|false>  $environment
     * @return array<string, string>
     */
    private function checkoutBlobs(string $mirror, string $commit, int $available, array $environment, bool $shouldCheckSize = true): array
    {
        $format = $shouldCheckSize ? ['-l'] : [];
        $tree = $this->git($mirror, ['ls-tree', '-r', '-z', ...$format, $commit], $environment, 30, max(1, $available));

        $blobs = [];
        foreach (explode("\0", $tree) as $entry) {
            if (preg_match('/\A[0-7]+ blob ([a-f0-9]+)(?: +([0-9]+))?\t(.*)\z/s', $entry, $matches) === 1) {
                if ($shouldCheckSize) {
                    $available -= (int) $matches[2];
                }

                if ($available < 0) {
                    throw new RuntimeException('Git source checkout exceeds the configured size limit.');
                }

                $blobs[$matches[3]] = $matches[1];
            }
        }

        return $blobs;
    }

    private function assertMirrorSize(string $mirror, int $limit): int
    {
        $bytes = 0;
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($mirror, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($entries as $entry) {
            $bytes += $entry->isLink() ? 0 : $entry->getSize();

            if ($bytes > $limit) {
                throw new RuntimeException('Git source mirror exceeds the configured size limit.');
            }
        }

        return $bytes;
    }

    /**
     * Git can fall back to SSH_ASKPASS over HTTPS even with terminal prompts disabled.
     * Strip ambient credentials, helpers, Git config and proxies before adding scoped auth.
     * Redirect HOME so Git's HTTP transport cannot load the worker's .netrc.
     *
     * Shared with the credential test probe so egress matches sync (#493 red team).
     *
     * @return array<string, string|false>
     */
    public function environment(): array
    {
        $environment = [];

        foreach (array_keys(getenv() + $_SERVER + $_ENV) as $key) {
            if (is_string($key) && (
                str_starts_with($key, 'GIT_')
                || str_starts_with($key, 'GCM_')
                || str_contains($key, '_ASKPASS')
                || in_array($key, self::INHERITED_CREDENTIAL_VARIABLES, true)
                || str_ends_with(strtolower($key), '_proxy')
            )) {
                $environment[$key] = false;
            }
        }

        return array_replace($environment, [
            'HOME' => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_ALLOW_PROTOCOL' => 'https',
            'GIT_LFS_SKIP_SMUDGE' => '1',
            'GIT_NO_LAZY_FETCH' => '1',
        ]);
    }

    /**
     * Refuse to talk to remotes when git cannot honour the DNS pin.
     *
     * @param  array<string, string|false>  $environment
     */
    public function requireCurloptResolveSupport(string $directory, array $environment, int $limit): void
    {
        if (! str_contains($this->git($directory, ['help', '--config'], $environment, 10, $limit), 'http.curloptResolve')) {
            throw new RuntimeException('Git with http.curloptResolve support is required for source sync.');
        }
    }

    /**
     * The OS caps individual files, including packs, before they can exhaust scratch space.
     * Bound captured output and keep raw remote diagnostics out of sync reports.
     *
     * @param  list<string>  $arguments
     * @param  array<string, string|false>  $environment
     */
    private function git(
        string $directory,
        array $arguments,
        array $environment,
        int $timeout,
        int $limit,
        bool $shouldDiscardOutput = false,
        bool $canFail = false,
        bool $isNetworkOperation = false,
        bool $isAnonymousGithub = false,
    ): string {
        $command = [
            '/bin/sh', '-c', 'ulimit -f "$1" || exit 1; shift; exec "$@"', 'instituta-git',
            (string) max(1, intdiv($limit, 512)), 'git',
            '-c', 'core.hooksPath=/dev/null',
            ...$arguments,
        ];
        $process = Process::path($directory)->env($environment)->timeout($timeout);
        $outputBytes = 0;

        try {
            $result = $shouldDiscardOutput
                ? $process->quietly()->run($command)
                : $process->run($command, function (string $type, string $output) use (&$outputBytes): void {
                    $outputBytes += strlen($output);

                    if ($outputBytes > 8 * 1024 * 1024) {
                        throw new RuntimeException('Git source metadata exceeds the configured size limit.');
                    }
                });
        } catch (ProcessTimedOutException) {
            throw new RuntimeException('Git source operation timed out.');
        }

        if ($result->failed()) {
            if ($canFail) {
                return '';
            }

            if ($isNetworkOperation) {
                $classifier = app(ClassifyGitRemoteAuthFailureService::class);
                $failure = $isAnonymousGithub
                    ? $classifier->fromAnonymousGithubOutput($result->errorOutput())
                    : $classifier->fromProcessOutput($result->errorOutput(), $result->output());

                if ($failure !== null) {
                    throw new GitRemoteAuthException($failure);
                }
            }

            throw new RuntimeException('Git source operation failed. Check the repository, ref, Git credentials and size limit.');
        }

        return $shouldDiscardOutput || $isNetworkOperation ? '' : $result->output();
    }
}
