<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\InstanceHealthService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Cache;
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
            ->where('instanceHealth.scheduler.isReadable', true)
            ->where('instanceHealth.excubiaUrl', null));

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->missing('instanceHealth'));
});

it('marks a missing scheduler heartbeat as never ran, not unreadable', function (): void {
    Cache::forget(InstanceHealthService::SCHEDULER_CACHE_KEY);
    Cache::forget(InstanceHealthService::CACHE_KEY);

    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()))
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('instanceHealth.scheduler.lastRunAt', null)
            ->where('instanceHealth.scheduler.isReadable', true));
});
