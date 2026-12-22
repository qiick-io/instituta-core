<?php

declare(strict_types=1);

use App\Models\OffboardingRequest;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

it('continues past a failed deletion and prunes exports from an older release directory', function (): void {
    $managed = 'client-exports/'.Str::uuid().'/'.Str::uuid();
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('deleteDirectory')->once()->with($managed)->andReturnFalse();
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);
    Log::spy();

    $oldRelease = storage_path('framework/testing/'.Str::uuid().'/releases/previous');
    $basename = 'client-20261201090000-'.Str::uuid();
    $legacy = $oldRelease.'/storage/instituta/exports/'.$basename;
    $operatorCopy = $oldRelease.'/operator/exports/'.$basename;
    File::ensureDirectoryExists($legacy);
    File::ensureDirectoryExists($operatorCopy);
    File::put($legacy.'/index.json', '{}');

    try {
        $failed = OffboardingRequest::factory()->create(['export_path' => $managed, 'requested_at' => now()->subDays(8)]);
        $expired = OffboardingRequest::factory()->create(['export_path' => $legacy, 'requested_at' => now()->subDays(8)]);
        $operator = OffboardingRequest::factory()->create(['export_path' => $operatorCopy, 'requested_at' => now()->subDays(8)]);

        $this->artisan('instituta:prune-client-exports')->assertFailed();

        expect($failed->refresh()->export_path)->toBe($managed)
            ->and($expired->refresh()->export_path)->toBeNull()
            ->and(File::isDirectory($legacy))->toBeFalse()
            ->and($operator->refresh()->export_path)->toBe($operatorCopy)
            ->and(File::isDirectory($operatorCopy))->toBeTrue();
        Log::shouldHaveReceived('warning')->once();
    } finally {
        File::deleteDirectory(dirname($oldRelease, 2));
    }
});
