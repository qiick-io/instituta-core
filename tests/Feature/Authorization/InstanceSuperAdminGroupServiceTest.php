<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\InstanceSuperAdminGroupService;
use App\Services\Authorization\SuperAdminGuardService;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\ExclusiveSuperAdminException;
use Qiick\Access\Laravel\AccessContext;

beforeEach(function (): void {
    $this->seed(RoleSeeder::class);
});

it('treats a package refusal for missing authority as an authorization error', function (string $refusal): void {
    $user = User::factory()->create();
    $exception = ExclusiveSuperAdminException::{$refusal}($user);

    expect(fn () => app(SuperAdminGuardService::class)->validateRoleWrite(
        $user,
        static fn () => throw $exception,
        'roles',
        'Remove organisation roles.',
    ))->toThrow(AuthorizationException::class);
})->with(['promotionBy', 'scheduledChangeBy']);

it('refuses an instance super-admin grant from an API actor even with an administrator as the owner', function (bool $hasExplicitAdmin): void {
    $admin = grantInstanceSuperAdmin(User::factory()->create());
    $candidate = User::factory()->create();
    $this->actingAs($admin);
    $context = app(AccessContext::class);
    $context->push(new ActorContextData(ActorKindEnum::ApiKey, $admin, (string) Str::uuid()));

    try {
        expect(fn () => app(InstanceSuperAdminGroupService::class)->grant($candidate, $hasExplicitAdmin ? $admin : null))
            ->toThrow(AuthorizationException::class);
    } finally {
        $context->pop();
    }

    expect(UserGroup::query()->where('is_instance', true)->sole()->members()->allRelatedIds()->all())
        ->toBe([$admin->id]);
})->with(['current API actor' => false, 'explicit authorizing administrator' => true]);

it('refuses an instance super-admin grant from a regular web actor', function (): void {
    $admin = grantInstanceSuperAdmin(User::factory()->create());
    $actor = User::factory()->create();
    $candidate = User::factory()->create();
    $this->actingAs($actor);
    $context = app(AccessContext::class);
    $context->push(new ActorContextData(ActorKindEnum::WebSession, $actor));

    try {
        expect(fn () => app(InstanceSuperAdminGroupService::class)->grant($candidate))
            ->toThrow(AuthorizationException::class);
    } finally {
        $context->pop();
    }

    expect(UserGroup::query()->where('is_instance', true)->sole()->members()->allRelatedIds()->all())
        ->toBe([$admin->id]);
});

it('refuses an explicitly supplied authorizer who is not an instance super-admin', function (): void {
    $admin = grantInstanceSuperAdmin(User::factory()->create());
    $nonAdmin = User::factory()->create();
    $candidate = User::factory()->create();
    $this->actingAs($admin);
    $context = app(AccessContext::class);
    $currentActor = new ActorContextData(ActorKindEnum::WebSession, $admin);
    $context->push($currentActor);

    try {
        expect(fn () => app(InstanceSuperAdminGroupService::class)->grant($candidate, $nonAdmin))
            ->toThrow(AuthorizationException::class);

        $this->assertAuthenticatedAs($admin);
        expect(AccessContext::current())->toBe($currentActor);
    } finally {
        $context->pop();
    }

    expect(UserGroup::query()->where('is_instance', true)->sole()->members()->allRelatedIds()->all())
        ->toBe([$admin->id]);
});

it('refuses to revoke the last active instance super-admin through the group service', function (): void {
    $admin = grantInstanceSuperAdmin(User::factory()->create());
    $this->actingAs($admin);
    $context = app(AccessContext::class);
    $context->push(new ActorContextData(ActorKindEnum::WebSession, $admin));

    try {
        expect(fn () => app(InstanceSuperAdminGroupService::class)->revoke($admin))
            ->toThrow(LogicException::class, 'Resource group change would remove the last active super-admin.');
    } finally {
        $context->pop();
    }

    expect(UserGroup::query()->where('is_instance', true)->sole()->members()->allRelatedIds()->all())
        ->toBe([$admin->id]);
});
