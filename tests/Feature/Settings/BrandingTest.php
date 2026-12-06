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
