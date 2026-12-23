<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\AppBuildService;
use Illuminate\Support\Facades\File;

it('shares the configured build id on inertia pages', function (): void {
    config([
        'app.version' => '0.9.0-beta.1',
        'app.build' => 'abcdef1234567890abcdef1234567890abcdef12',
    ]);

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('appVersion', '0.9.0-beta.1')
            ->where('appBuild.id', 'abcdef1')
            ->where(
                'appBuild.url',
                'https://github.com/qiick-io/instituta-core/commit/abcdef1234567890abcdef1234567890abcdef12',
            ));
});

it('records the current commit with instituta:record-build', function (): void {
    $buildFile = app(AppBuildService::class)->buildFile();
    expect($buildFile)->not->toBe(base_path('bootstrap/cache/build.json'));

    File::delete($buildFile);

    $this->artisan('instituta:record-build')->assertSuccessful();

    expect(is_file($buildFile))->toBeTrue();

    $recorded = json_decode((string) file_get_contents($buildFile), true);

    expect($recorded)->toBeArray()
        ->and($recorded['commit'] ?? null)->toMatch('/^[0-9a-f]{40}$/')
        ->and($recorded['built_at'] ?? null)->toBeString();
});

it('pre-paints accessibility classes from unencrypted cookies', function (): void {
    $html = $this->withUnencryptedCookie('accessibility_high_contrast', '1')
        ->withUnencryptedCookie('accessibility_reduce_motion', '1')
        ->get(route('login'))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('high-contrast')
        ->and($html)->toContain('reduce-motion');
});
