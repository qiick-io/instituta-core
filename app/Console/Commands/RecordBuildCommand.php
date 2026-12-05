<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\AppBuildService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Records the commit of this build in `bootstrap/cache/build.json` so the
 * sidebar can show the build ID when the deploy removes `.git`. Composer runs
 * it after every install; without git it records nothing and still succeeds.
 */
class RecordBuildCommand extends Command
{
    protected $signature = 'instituta:record-build';

    protected $description = 'Record the commit of this build for the version shown in the sidebar';

    public function handle(AppBuildService $appBuild): int
    {
        try {
            $probe = Process::path(base_path())->timeout(10)->run('git rev-parse --show-toplevel HEAD');

            if (! $probe->successful() && str_contains($probe->errorOutput(), 'not a git repository')) {
                $this->dropStaleStamp($appBuild);

                return self::SUCCESS;
            }

            $commit = $this->commitOf($probe->successful() ? $probe->output() : '');

            if ($commit === null) {
                $this->components->warn('No build ID recorded: git did not report this app\'s commit.');

                return self::SUCCESS;
            }

            $temporaryFile = $appBuild->buildFile().'.'.getmypid().'.tmp';
            File::put(
                $temporaryFile,
                (string) json_encode([
                    'commit' => $commit,
                    'built_at' => now()->utc()->toIso8601ZuluString(),
                ]),
            );
            File::move($temporaryFile, $appBuild->buildFile());
            $this->components->info('Recorded build '.substr($commit, 0, 7).'.');
        } catch (Throwable $exception) {
            $this->components->warn('No build ID recorded: '.$exception->getMessage());
        }

        return self::SUCCESS;
    }

    private function dropStaleStamp(AppBuildService $appBuild): void
    {
        File::delete($appBuild->buildFile());

        if (File::exists($appBuild->buildFile())) {
            $this->components->warn('An earlier build ID could not be removed: '.$appBuild->buildFile());

            return;
        }

        $this->components->info('No git checkout of this app here: no build ID recorded.');
    }

    private function commitOf(string $output): ?string
    {
        $lines = explode("\n", trim($output));

        if (count($lines) !== 2 || realpath(trim($lines[0])) !== realpath(base_path())) {
            return null;
        }

        $commit = trim($lines[1]);

        return preg_match('/^[0-9a-f]{40}$/', $commit) === 1 ? $commit : null;
    }
}
