<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    Storage::fake('local');
});

it('stores and serves branding from the configured private disk', function (): void {
    config(['instituta.files_disk' => 's3']);
    Storage::fake('s3');
    $admin = grantInstanceSuperAdmin(User::factory()->create());

    $this->actingAs($admin)->put(route('appearance.update'), [
        'theme_preset' => 'salvia',
        'default_appearance' => 'system',
        'project_logo' => UploadedFile::fake()->image('logo.png', 32, 32),
    ])->assertRedirect();

    $path = app(SettingsRepositoryService::class)->all()['project_logo'];
    Storage::disk('s3')->assertExists((string) $path);
    $this->get(route('branding.show', ['asset' => 'logo']))->assertOk();
});

it('shows appearance branding urls to the instance super-admin', function (): void {
    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()))
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/appearance')
            ->where('appearance.branding.logoUrl', null)
            ->where('appearance.branding.logoDarkUrl', null)
            ->where('appearance.branding.faviconUrl', null));
});

it('uploads and clears branding files without dropping theme fields', function (): void {
    $admin = grantInstanceSuperAdmin(User::factory()->create());
    $logo = UploadedFile::fake()->image('logo.png', 64, 64);

    $this->actingAs($admin)
        ->put(route('appearance.update'), [
            'theme_preset' => 'salvia',
            'project_color' => '#123456',
            'project_color_dark' => '',
            'default_appearance' => 'system',
            'project_logo' => $logo,
        ])
        ->assertRedirect(route('appearance.edit'));

    $settings = app(SettingsRepositoryService::class);
    expect($settings->projectColor())->toBe('#123456')
        ->and($settings->all()['project_logo'])->not->toBeNull();

    $path = $settings->all()['project_logo'];
    expect(is_string($path))->toBeTrue();
    Storage::disk('local')->assertExists((string) $path);

    $this->actingAs($admin)
        ->put(route('appearance.update'), [
            'theme_preset' => 'salvia',
            'project_color' => '#123456',
            'project_color_dark' => '',
            'default_appearance' => 'system',
            'remove_files' => ['project_logo'],
        ])
        ->assertRedirect(route('appearance.edit'));

    expect(app(SettingsRepositoryService::class)->all()['project_logo'])->toBeNull()
        ->and(app(SettingsRepositoryService::class)->projectColor())->toBe('#123456');
});

it('serves an uploaded branding asset publicly and 404s when missing', function (): void {
    $admin = grantInstanceSuperAdmin(User::factory()->create());
    $logo = UploadedFile::fake()->image('logo.png', 32, 32);

    $this->actingAs($admin)
        ->put(route('appearance.update'), [
            'theme_preset' => 'salvia',
            'project_color' => '',
            'project_color_dark' => '',
            'default_appearance' => 'system',
            'project_logo' => $logo,
        ])
        ->assertRedirect();

    $this->get(route('branding.show', ['asset' => 'logo']))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $this->get(route('branding.show', ['asset' => 'favicon']))
        ->assertNotFound();

    $this->get(route('branding.show', ['asset' => 'not-a-real-asset']))
        ->assertNotFound();
});

it('rejects appearance updates from users who are not instance admins', function (): void {
    $this->actingAs(User::factory()->create())
        ->put(route('appearance.update'), [
            'theme_preset' => 'salvia',
            'default_appearance' => 'system',
        ])
        ->assertForbidden();
});

it('requires a matching raster extension and detected content on each branding field', function (string $filename, string $format): void {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>';
    $bytes = match ($format) {
        'png' => UploadedFile::fake()->image('logo.png')->get(),
        'svgz' => gzencode($svg),
        'xml' => "\xEF\xBB\xBF".'<?xml version="1.0"?>'.$svg,
        'html' => '<!doctype html><title>Brand</title>',
        default => $svg,
    };
    $fixture = UploadedFile::fake()->createWithContent($filename, $bytes);
    $upload = new UploadedFile($fixture->getPathname(), $filename, 'image/png', null, true);

    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()))
        ->put(route('appearance.update'), [
            'theme_preset' => 'salvia',
            'default_appearance' => 'system',
            'project_logo' => $upload,
            'project_logo_dark' => $upload,
            'public_favicon' => $upload,
        ])
        ->assertSessionHasErrors(['project_logo', 'project_logo_dark', 'public_favicon']);

    expect(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'SVG' => ['brand.svg', 'svg'],
    'SVG with raster name' => ['brand.png', 'svg'],
    'XML SVG with raster name' => ['brand.png', 'xml'],
    'compressed SVG with raster name' => ['brand.png', 'svgz'],
    'HTML with raster name' => ['brand.png', 'html'],
    'PNG with SVG extension' => ['brand.svg', 'png'],
    'PNG with mismatched raster extension' => ['brand.jpg', 'png'],
]);

it('serves a real ICO with an explicit raster response type', function (): void {
    $icon = new UploadedFile(public_path('favicon.ico'), 'favicon.ico', 'application/octet-stream', null, true);

    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()))
        ->put(route('appearance.update'), [
            'theme_preset' => 'salvia',
            'default_appearance' => 'system',
            'public_favicon' => $icon,
        ])
        ->assertRedirect(route('appearance.edit'))
        ->assertSessionHasNoErrors();

    $this->get(route('branding.show', ['asset' => 'favicon']))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/x-icon')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('falls back for legacy SVG branding and leaves the saved values available for replacement', function (): void {
    grantInstanceSuperAdmin(User::factory()->create());

    $legacy = [
        'project_logo' => 'branding/legacy.svg',
        'project_logo_dark' => 'branding/legacy-dark.SVG',
        'public_favicon' => 'branding/legacy.svgz',
    ];
    $settings = app(SettingsRepositoryService::class);
    $settings->save($legacy);

    foreach ($legacy as $path) {
        Storage::disk('local')->put($path, '<svg xmlns="http://www.w3.org/2000/svg"/>');
    }

    expect($settings->brandingUrls())->toBe(['logoUrl' => null, 'logoDarkUrl' => null, 'faviconUrl' => null])
        ->and(array_intersect_key($settings->all(), $legacy))->toEqual($legacy);

    foreach (array_keys(SettingsRepositoryService::BRANDING_ASSETS) as $asset) {
        $this->get(route('branding.show', ['asset' => $asset]))->assertNotFound();
    }

    $this->get(route('login'))->assertOk()->assertSee('/favicon.ico', false);
});
