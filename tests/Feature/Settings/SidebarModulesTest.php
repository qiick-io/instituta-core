<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

it('shows sidebar modules to the instance super-admin', function (): void {
    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()))
        ->get(route('instance.sidebar.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/sidebar')
            ->has('project.sidebar_modules')
            ->where('project.sidebar_modules.0.id', 'dashboard'));
});

it('saves sidebar module order and visibility', function (): void {
    $modules = app(SettingsRepositoryService::class)->sidebarModules();
    $modules[1]['enabled'] = false;

    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()))
        ->put(route('instance.sidebar.update'), [
            'sidebar_modules' => $modules,
        ])
        ->assertRedirect(route('instance.sidebar.edit'));

    $saved = app(SettingsRepositoryService::class)->sidebarModules();
    expect($saved[1]['enabled'])->toBeFalse()
        ->and($saved[0]['id'])->toBe('dashboard')
        ->and($saved[0]['enabled'])->toBeTrue();
});

it('keeps the sidebar page from users who are not instance admins', function (): void {
    $this->actingAs(User::factory()->create())
        ->get(route('instance.sidebar.edit'))
        ->assertForbidden();
});

it('rejects an unknown sidebar module id', function (): void {
    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()))
        ->from(route('instance.sidebar.edit'))
        ->put(route('instance.sidebar.update'), [
            'sidebar_modules' => [
                ['id' => 'not-a-module', 'enabled' => true, 'locked' => false],
            ],
        ])
        ->assertRedirect(route('instance.sidebar.edit'))
        ->assertSessionHasErrors('sidebar_modules.0.id');
});
