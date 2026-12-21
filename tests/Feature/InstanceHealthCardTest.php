<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\InstanceHealthService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

it('sends the instance health snapshot only to the instance super-admin', function (): void {
    InstanceHealthService::recordSchedulerHeartbeat();

    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()))
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('instanceHealth')
            ->has('instanceHealth.queue.pending')
            ->has('instanceHealth.disk.freeBytes')
            ->where('instanceHealth.excubiaUrl', null));

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->missing('instanceHealth'));
});
