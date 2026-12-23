<?php

declare(strict_types=1);

namespace App\Services;

use Throwable;

/**
 * The build ID under the version in the sidebar (app-ui shell.md).
 *
 * Prefer `APP_BUILD` / `config('app.build')` from the deploy, then the commit
 * `instituta:record-build` wrote to `bootstrap/cache/build.json`. A 7–40 hex
 * value is shortened to 7 characters and linked to the product repository.
 *
 * @return array{id: string, url: string|null}|null
 */
final class AppBuildService
{
    private const string UPSTREAM_COMMIT_URL = 'https://github.com/qiick-io/instituta-core/commit/';

    public function __construct(private readonly ?string $buildFile = null) {}

    /**
     * @return array{id: string, url: string|null}|null
     */
    public function current(?string $build = null): ?array
    {
        $build ??= $this->configuredOrRecordedBuild();

        if ($build === null) {
            return null;
        }

        if (preg_match('/^[0-9a-f]{7,40}$/', $build) === 1) {
            return [
                'id' => substr($build, 0, 7),
                'url' => self::UPSTREAM_COMMIT_URL.$build,
            ];
        }

        return ['id' => mb_substr($build, 0, 40), 'url' => null];
    }

    public function buildFile(): string
    {
        return $this->buildFile ?? base_path('bootstrap/cache/build.json');
    }

    /**
     * The full configured or recorded build ID. The sidebar shortens a commit SHA; the card keeps the whole value.
     */
    public function configuredOrRecordedBuildId(): ?string
    {
        $build = $this->configuredOrRecordedBuild();

        return is_string($build) && $build !== '' ? $build : null;
    }

    private function configuredOrRecordedBuild(): ?string
    {
        $configuredBuild = config('app.build');

        if (is_string($configuredBuild) && trim($configuredBuild) !== '') {
            return trim($configuredBuild);
        }

        try {
            $recordedBuild = is_file($this->buildFile())
                ? json_decode((string) file_get_contents($this->buildFile()), true)
                : null;
        } catch (Throwable) {
            $recordedBuild = null;
        }

        return is_array($recordedBuild) && is_string($recordedBuild['commit'] ?? null)
            ? $recordedBuild['commit']
            : null;
    }
}
