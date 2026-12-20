<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Seed default application roles and attach permissions.
 *
 * Admin receives organisation-level permissions. Readers rely on brain grants for content access.
 */
class RoleSeeder extends Seeder
{
    /**
     * Create roles and sync their permission sets.
     */
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $guard = config('auth.defaults.guard', 'web');
        // Global role definitions: organisation_id null (fleet schema). Assignments are per org.
        $teamKey = config('permission.column_names.team_foreign_key', 'organisation_id');
        $definition = static fn (string $name): array => config('permission.teams')
            ? ['name' => $name, 'guard_name' => $guard, $teamKey => null]
            : ['name' => $name, 'guard_name' => $guard];

        $superAdmin = Role::query()->firstOrCreate(
            $definition(RoleEnum::SuperAdmin->value),
            ['is_system' => true, 'is_assignable' => true],
        );

        $admin = Role::query()->firstOrCreate(
            $definition(RoleEnum::Admin->value),
            ['is_system' => false, 'is_assignable' => true],
        );

        $reader = Role::query()->firstOrCreate(
            $definition(RoleEnum::Reader->value),
            ['is_system' => false, 'is_assignable' => true],
        );

        $defaultPermissions = Permission::query()->where('guard_name', $guard)
            ->whereNotIn('name', [
                PermissionEnum::CanManageSourcePersonalData->value, PermissionEnum::CanManageSourceDisclosure->value,
            ])
            ->pluck('name');

        // Spatie's sync detaches, then attaches. One transaction with the roles locked first keeps the
        // empty moment in between from being read or assigned.
        DB::transaction(function () use ($superAdmin, $admin, $reader, $defaultPermissions, $guard): void {
            Role::lockDefinitions(guard: $guard);
            $superAdmin->syncPermissions($defaultPermissions);
            $admin->syncPermissions($defaultPermissions->diff(PermissionEnum::instanceOnlyValues()));
            $reader->syncPermissions([]);
        });
    }
}
