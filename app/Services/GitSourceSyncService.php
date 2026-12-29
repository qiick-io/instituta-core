<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\GitBlobFetchUnsupportedException;
use App\Exceptions\GitRemoteAuthException;
use App\Models\Source;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;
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
    private const string OBJECT_ID = '(?:[a-f0-9]{40}|[a-f0-9]{64})';

    private const array FETCH_OPTIONS = [
        'fetch', '--quiet', '--no-auto-gc', '--no-recurse-submodules', '--no-tags',
    ];

    private const string BLOB_FETCH_UNSUPPORTED = 'instituta.blobFetchUnsupported';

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

        // GitHub repositories have one canonical owner/name spelling; anything else (encoded or nested
        // paths) could resolve to a repository the never-ingest check did not see.
        if ($host === 'github.com' && preg_match('#\A/[a-z\d][a-z\d-]*/[a-z\d_.-]+/?\z#iD', $path) !== 1) {
            throw new InvalidArgumentException('GitHub sources require a https://github.com/owner/repository URL.');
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
        $mirror = self::mirrorPath($source->id);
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

        $deadline = hrtime(true) + $timeout * 1_000_000_000;
        $networkGit = function (string $directory, array $arguments, int $available, ?string $input = null) use ($transport, $networkEnvironment, $deadline, $isAnonymousGithub): string {
            $remaining = (int) ceil(($deadline - hrtime(true)) / 1_000_000_000);
            if ($remaining < 1) {
                throw new RuntimeException('Git source operation timed out.');
            }

            return $this->git($directory, [...$transport, ...array_values($arguments)], $networkEnvironment, $remaining, $available,
                isNetworkOperation: true, isAnonymousGithub: $isAnonymousGithub, input: $input);
        };

        try {
            $reference = $source->ref;
            $reference = $reference === null || $reference === '' ? 'HEAD' : $reference;
            // Version labels only need advertised tag IDs. Fetching their objects can pull in unrelated history.
            $patterns = $reference === 'HEAD' ? ['HEAD', 'refs/tags/*'] : ['HEAD', 'refs/tags/*', 'refs/heads/'.$reference, $reference];
            $advertised = $networkGit(dirname($mirror), ['ls-remote', '--', $remote['url'], ...$patterns], $limit);
            $references = [];
            $versions = [];
            foreach (explode("\n", $advertised) as $line) {
                if (preg_match('~\A('.self::OBJECT_ID.')\t(HEAD|refs/(?:heads|tags)/[^\x00-\x20\x7f:*?]+)\z~D', $line, $matches) !== 1
                    || str_ends_with($matches[2], '^{}')) {
                    continue;
                }

                $references[$matches[2]] = $matches[1];
                if (str_starts_with($matches[2], 'refs/tags/')) {
                    $versions[] = ['label' => substr($matches[2], strlen('refs/tags/')), 'commit' => $matches[1]];
                }
            }

            if (! is_dir($mirror.'/.git') || trim($this->git($mirror, ['config', '--local', '--get', 'remote.origin.url'], $environment, 10, $limit, canFail: true)) !== $remote['url']) {
                File::deleteDirectory($mirror);
                $objectId = reset($references);
                $objectFormat = is_string($objectId) && strlen($objectId) === 64 ? 'sha256' : 'sha1';
                $this->git(dirname($mirror), ['init', '--quiet', '--object-format='.$objectFormat, '--', $mirror], $environment, 10, $limit);
                $this->git($mirror, ['config', '--local', 'remote.origin.url', $remote['url']], $environment, 10, $limit);
            }

            $selected = $this->selectReference($reference, $references);
            if ($selected !== null) {
                $refspec = match (true) {
                    str_starts_with($selected, 'refs/heads/') => '+'.$selected.':refs/remotes/origin/'.substr($selected, strlen('refs/heads/')),
                    str_starts_with($selected, 'refs/tags/') => '+'.$selected.':'.$selected,
                    default => $selected,
                };
                $refspecs = [$refspec];
                $candidates = ['FETCH_HEAD'];
            } else {
                // Older configurations can name a revision expression or an abbreviated object ID.
                $refspecs = ['HEAD', '+refs/heads/*:refs/remotes/origin/*', '+refs/tags/*:refs/tags/*'];
                $candidates = ['refs/remotes/origin/'.$reference, $reference];
            }

            $fetchTarget = [...($selected === null ? ['--prune'] : []), '--refmap=', '--', 'origin', ...$refspecs];
            $shouldFilterBlobs = trim($this->git($mirror, ['config', '--local', '--get', self::BLOB_FETCH_UNSUPPORTED], $environment, 10, $limit, canFail: true)) !== 'true';
            $remaining = $limit - $this->assertMirrorSize($mirror.'/.git', $limit);
            $networkGit($mirror, [...self::FETCH_OPTIONS, $shouldFilterBlobs ? '--filter=blob:none' : '--no-filter', ...$fetchTarget], max(1, $remaining));
            $commit = $this->resolveCommit($mirror, $candidates, $environment, $limit);

            // Fetch missing objects in one explicit, pinned operation. Local Git may never
            // use the promisor remote on its own, including during size checks or checkout.
            $objects = $this->git($mirror, ['rev-list', '--objects', '--no-object-names', '--missing=print', '--no-walk', $commit], $environment, 30, $limit);
            preg_match_all('~^\?('.self::OBJECT_ID.')$~m', $objects, $missing);
            if ($missing[1] !== []) {
                $remaining = $limit - $this->assertMirrorSize($mirror.'/.git', $limit);
                if ($shouldFilterBlobs) {
                    try {
                        $networkGit($mirror, ['-c', 'fetch.negotiationAlgorithm=noop', ...self::FETCH_OPTIONS, '--filter=blob:none', '--no-write-fetch-head', '--stdin', '--', 'origin'],
                            max(1, $remaining), implode("\n", $missing[1])."\n");
                    } catch (GitBlobFetchUnsupportedException) {
                        $shouldFilterBlobs = false;
                    }
                }

                if (! $shouldFilterBlobs) {
                    // Negotiation would otherwise skip commits the mirror has only partially downloaded.
                    $remaining = $limit - $this->assertMirrorSize($mirror.'/.git', $limit);
                    $networkGit($mirror, [...self::FETCH_OPTIONS, '--refetch', '--no-filter', ...$fetchTarget], max(1, $remaining));
                    $commit = $this->resolveCommit($mirror, $candidates, $environment, $limit);
                    $this->git($mirror, ['config', '--local', self::BLOB_FETCH_UNSUPPORTED, 'true'], $environment, 10, $limit);
                }
            }

            $repositoryBytes = $this->assertMirrorSize($mirror.'/.git', $limit);
            $blobs = $this->checkoutBlobs($mirror, $commit, $limit - $repositoryBytes, $environment);
            $this->git($mirror, ['checkout', '--quiet', '--detach', $commit], $environment, min(30, $timeout), $limit, shouldDiscardOutput: true);
            $this->assertMirrorSize($mirror, $limit);
        } catch (Throwable $exception) {
            // Mirrors are scratch. Clear a partial update or an oversized tree before a retry.
            File::deleteDirectory($mirror);

            throw $exception;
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
        if (! $this->hasAncestor($mirror, $previous, $commit)) {
            return null;
        }

        $environment = $this->environment();
        $limit = Config::integer('instituta.ingest.git_max_mib') * 1024 * 1024;

        try {
            return $this->checkoutBlobs($mirror, $previous, $limit, $environment, shouldCheckSize: false);
        } catch (RuntimeException) {
            // The new checkout is valid even when the mirror cannot enumerate the old tree.
            return null;
        }
    }

    /** The worker and the source sync share the same local Git mirror. */
    public static function mirrorPath(string $sourceId): string
    {
        return storage_path('app/instituta/sources/'.$sourceId);
    }

    /** Trust approval and gap resolutions follow verified history. */
    public function hasAncestor(string $mirror, string $previous, string $commit, int $timeout = 30): bool
    {
        if (preg_match('/\A'.self::OBJECT_ID.'\z/', $previous) !== 1) {
            return false;
        }

        $limit = Config::integer('instituta.ingest.git_max_mib') * 1024 * 1024;

        return trim($this->git($mirror, ['merge-base', $previous, $commit], $this->environment(), $timeout, $limit, canFail: true)) === $previous;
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

    /**
     * Read format markers without checking out files or importing repository content.
     *
     * @param  list<string>  $transport
     * @param  array<string, string|false>  $environment
     * @return array{files: list<string>, manifest: string|null}
     */
    public function inspectTree(string $directory, string $url, string $ref, ?string $path, array $transport, array $environment, int $timeout, int $limit): array
    {
        if (strlen($ref) > 255 || preg_match('#\A[\w./-]+\z#D', $ref) !== 1 || str_starts_with($ref, '-')) {
            throw ValidationException::withMessages(['ref' => __('sources.invalid_branch')]);
        }

        $this->git($directory, ['init', '--bare', '--template='], $environment, $timeout, $limit);
        $this->git($directory, [...$transport, 'fetch', '--depth=1', '--filter=blob:limit=65536', '--no-tags', '--no-recurse-submodules', '--', $url, $ref],
            $environment, $timeout, $limit, shouldDiscardOutput: true, isNetworkOperation: true);
        $tree = $path === null ? 'FETCH_HEAD^{tree}' : 'FETCH_HEAD:'.$path;

        if ($path !== null && $this->git($directory, ['cat-file', '-t', $tree], $environment, $timeout, $limit, canFail: true) !== "tree\n") {
            throw ValidationException::withMessages(['path' => __('sources.invalid_folder')]);
        }

        $markers = ['instituta.json', '.basic-memory', 'registry.json'];
        $entries = $this->git($directory, ['ls-tree', '-z', $tree, '--', ...$markers], $environment, $timeout, $limit);
        $files = [];
        $manifest = null;
        foreach (explode("\0", $entries) as $entry) {
            if (preg_match('/\A(?:100[0-7]+ blob|040000 tree) [a-f0-9]+\t(.+)\z/D', $entry, $matches) === 1) {
                $files[] = $matches[1];
            }
        }

        if (in_array('instituta.json', $files, true)) {
            $object = $tree === 'FETCH_HEAD^{tree}' ? 'FETCH_HEAD:instituta.json' : $tree.'/instituta.json';
            $size = $this->git($directory, ['cat-file', '-s', $object], $environment, $timeout, $limit, canFail: true);
            if (ctype_digit(trim($size)) && (int) $size <= 64 * 1024) {
                $manifest = $this->git($directory, ['cat-file', 'blob', $object], $environment, $timeout, $limit, canFail: true);
            }
        }

        return ['files' => $files, 'manifest' => $manifest];
    }

    /** @param array<string, string> $references */
    private function selectReference(string $reference, array $references): ?string
    {
        if ($reference === 'HEAD' || preg_match('/\A'.self::OBJECT_ID.'\z/', $reference) === 1) {
            return $reference;
        }

        foreach (['refs/heads/'.$reference, $reference, 'refs/tags/'.$reference] as $candidate) {
            if (isset($references[$candidate])) {
                return $candidate;
            }
        }

        if (str_starts_with($reference, 'refs/heads/') || str_starts_with($reference, 'refs/tags/')) {
            throw new RuntimeException('Git source did not resolve to a commit.');
        }

        return null;
    }

    /**
     * @param  list<string>  $candidates
     * @param  array<string, string|false>  $environment
     */
    private function resolveCommit(string $mirror, array $candidates, array $environment, int $limit): string
    {
        foreach ($candidates as $candidate) {
            $commit = trim($this->git($mirror, ['rev-parse', '--verify', '--quiet', '--end-of-options', $candidate.'^{commit}'], $environment, 10, $limit, canFail: true));

            if (preg_match('/\A'.self::OBJECT_ID.'\z/', $commit) === 1) {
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
        ?string $input = null,
    ): string {
        $command = [
            '/bin/sh', '-c', 'ulimit -f "$1" || exit 1; shift; exec "$@"', 'instituta-git',
            (string) max(1, intdiv($limit, 512)), 'git',
            '-c', 'core.hooksPath=/dev/null',
            ...$arguments,
        ];
        if (! $isNetworkOperation) {
            $environment['GIT_ALLOW_PROTOCOL'] = '';
        } else {
            $environment['LC_ALL'] = 'C';
        }

        // Scratch directories must never pick up the app checkout's local Git configuration.
        $environment['GIT_CEILING_DIRECTORIES'] = dirname($directory);
        $process = Process::path($directory)->env($environment)->timeout($timeout)->input($input);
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

                if ($input !== null && str_contains($result->errorOutput(), 'Server does not allow request for unadvertised object')) {
                    throw new GitBlobFetchUnsupportedException;
                }
            }

            throw new RuntimeException('Git source operation failed. Check the repository, ref, Git credentials and size limit.');
        }

        return $shouldDiscardOutput ? '' : $result->output();
    }
}
