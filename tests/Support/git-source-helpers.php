<?php

declare(strict_types=1);

use App\Models\Source;
use App\Services\GitSourceSyncService;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;

/**
 * Exercise the production Git entry point with recorded tree and ancestry responses
 * and a checkout that contains only the fixture commit's files.
 *
 * @param  array<string, array<string, string>>  $commits
 * @param  array<string, string>  $parents
 * @param  list<string>  $unavailableTrees
 */
function fakeIncrementalGitCheckout(Source $source, array $commits, array $parents, string &$head, array $unavailableTrees = []): string
{
    $host = strtolower((string) parse_url($source->remote_url ?? '', PHP_URL_HOST));
    $port = parse_url($source->remote_url ?? '', PHP_URL_PORT) ?? 443;
    config(['instituta.ingest.git_allowed_hosts' => $host.':'.$port]);
    $remote = app(GitSourceSyncService::class)->validateRemote($source->remote_url)['url'];
    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with($host)->andReturn(['8.8.8.8']);
    app()->instance(HostResolverContract::class, $resolver);
    app()->forgetInstance(RemoteUrlGuard::class);

    $mirror = storage_path('app/instituta/sources/'.$source->id);
    File::ensureDirectoryExists($mirror.'/.git');

    Process::fake(function (PendingProcess $process) use ($commits, $parents, &$head, $mirror, $unavailableTrees, $remote) {
        $command = (array) $process->command;
        if (in_array('ls-tree', $command, true)) {
            if (! in_array('-l', $command, true) && in_array(last($command), $unavailableTrees, true)) {
                return Process::result(exitCode: 128);
            }

            $entries = '';
            foreach ($commits[last($command)] as $path => $contents) {
                $sha = sha1('blob '.strlen($contents)."\0".$contents);
                $size = in_array('-l', $command, true) ? ' '.strlen($contents) : '';
                $entries .= sprintf("100644 blob %s%s\t%s\0", $sha, $size, $path);
            }

            return Process::result(output: $entries);
        }

        if (in_array('merge-base', $command, true)) {
            $previous = $command[count($command) - 2];

            return ($parents[$head] ?? null) === $previous
                ? Process::result(output: $previous."\n")
                : Process::result(exitCode: 1);
        }

        if (in_array('checkout', $command, true)) {
            foreach (File::allFiles($mirror) as $file) {
                File::delete($file->getPathname());
            }

            foreach (File::directories($mirror) as $directory) {
                if (basename($directory) !== '.git') {
                    File::deleteDirectory($directory);
                }
            }

            foreach ($commits[$head] as $path => $contents) {
                File::ensureDirectoryExists(dirname($mirror.'/'.$path));
                File::put($mirror.'/'.$path, $contents);
            }
        }

        return Process::result(output: match (true) {
            in_array('help', $command, true) => "http.curloptResolve\n",
            in_array('remote.origin.url', $command, true) => $remote."\n",
            in_array('ls-remote', $command, true) => $head."\tHEAD\n".$head."\trefs/heads/main\n",
            in_array('rev-parse', $command, true) => $head."\n",
            default => '',
        });
    });

    return $mirror;
}
