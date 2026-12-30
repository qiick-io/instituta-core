<?php

declare(strict_types=1);

namespace Tests;

use App\Services\AppBuildService;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Laravel\Fortify\Features;
use Tests\Support\ConfirmsIdentityTrait;

abstract class TestCase extends BaseTestCase
{
    use ConfirmsIdentityTrait;

    /** A test that forgot its fake fails instead of calling the network or running a binary (F25). */
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Process::preventStrayProcesses();
    }

    public function createApplication(): Application
    {
        $application = parent::createApplication();

        // Build-stamp tests also write and delete a file in the bootstrap cache.
        $application->instance(AppBuildService::class, new AppBuildService(
            dirname($application->getCachedPackagesPath()).'/build.json',
        ));

        $parallelTestToken = $_SERVER['TEST_TOKEN'] ?? $_ENV['TEST_TOKEN'] ?? getenv('TEST_TOKEN');
        if (is_string($parallelTestToken) && $parallelTestToken !== '') {
            $parallelStoragePath = $application->basePath('storage/framework/testing/paratest-'.$parallelTestToken);
            File::ensureDirectoryExists($parallelStoragePath.'/framework/upgrade');
            $application->useStoragePath($parallelStoragePath);
        }

        return $application;
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
