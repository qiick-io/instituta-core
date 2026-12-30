<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SourceProviderEnum;
use App\Models\Source;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Reads pull-request metadata from the linked repository using its existing read connection. */
final readonly class GapPullRequestService
{
    public function __construct(private ResolveGitAuthService $auth) {}

    /**
     * Accept only a canonical PR path on the repository this source already syncs.
     * No agent-supplied host, credentials, query, redirect or ref reaches the HTTP client.
     *
     * @return array{repository: string, number: string}|null
     */
    public function match(Source $source, string $url): ?array
    {
        if (! in_array($source->provider, [SourceProviderEnum::Github, SourceProviderEnum::Git], true)
            || preg_match('#\Ahttps://github\.com(?::443)?/([a-z0-9][a-z0-9-]*/[a-z0-9_.-]+?)(?:\.git)?/?\z#i', $source->remote_url ?? '', $remote) !== 1
            || preg_match('#\Ahttps://github\.com/([a-z0-9][a-z0-9-]*/[a-z0-9_.-]+)/pull/([1-9][0-9]{0,9})/?\z#i', $url, $pull) !== 1
            || in_array(basename($remote[1]), ['.', '..'], true)
            || strcasecmp($remote[1], $pull[1]) !== 0) {
            return null;
        }

        return ['repository' => $remote[1], 'number' => $pull[2]];
    }

    /**
     * @param  array{repository: string, number: string}  $pull
     * @return array{commit: string|null, is_closed_without_merge: bool}|null
     */
    public function outcome(Source $source, array $pull): ?array
    {
        try {
            $auth = $this->auth->forSource($source, 'github.com');
            $request = Http::accept('application/vnd.github+json')->withoutRedirecting()->connectTimeout(3)->timeout(5);
            if ($auth !== null) {
                $request->withToken($auth->password);
            }

            $response = $request->get('https://api.github.com/repos/'.$pull['repository'].'/pulls/'.$pull['number']);
        } catch (ConnectionException|RuntimeException) {
            return null;
        }

        if (! $response->ok() || ! is_bool($response->json('merged'))) {
            return null;
        }

        $commit = $response->json('merge_commit_sha');

        return [
            'commit' => $response->json('merged') === true && is_string($commit) && preg_match('/\A[0-9a-f]{40}\z/', $commit) === 1 ? $commit : null,
            'is_closed_without_merge' => $response->json('merged') === false && $response->json('state') === 'closed',
        ];
    }
}
