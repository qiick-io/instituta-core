<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\WriteBrainGrantAction;
use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\BrainGrantData;
use App\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Role as ApplicationRole;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\Authorization\BrainGrantService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\InstanceSuperAdminGroupService;
use App\Services\SettingsRepositoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Groups\BootstrapInstanceSuperAdminAction;
use Qiick\Access\Groups\WriteResourceGroupAction;
use Qiick\Access\Resources\SyncResourceRolesAction;
use Spatie\Permission\Contracts\Role;
use Tests\Support\ActivityEventLabelsTestTrait;
use Tests\Support\ConnectorSchemaGuardService;
use Tests\Support\TruncatesCommittedRowsTrait;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class, ActivityEventLabelsTestTrait::class)
    ->beforeEach(function (): void {
        $this->recordActivityEventsForLabelCheck();
        $this->withoutVite();
        config(['instituta.ingest.local_source_roots' => [
            base_path('tests/Unit/Brain/Fixtures'), storage_path('framework/testing'), database_path('demo'),
        ]]);
        if (array_any($this->groups(), static fn (string $group): bool => str_starts_with($group, 'connector-runtime-'))) {
            $this->app->instance(ConnectorSchemaGuardService::class, new ConnectorSchemaGuardService);
        }
    })
    ->afterEach(function (): void {
        if ($this->app->bound(ConnectorSchemaGuardService::class)) {
            $this->app->make(ConnectorSchemaGuardService::class)->finish();
        }

        $this->assertRecordedActivityEventLabels();
    })
    ->in('Feature');

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Unit');

pest()->extend(TestCase::class)
    ->in('Arch');

// Two-session lock races (MySQL only, outside the default suites): `php artisan test tests/Concurrency`.
pest()->extend(TestCase::class)
    ->use(TruncatesCommittedRowsTrait::class)
    ->in('Concurrency');

// InnoDB full-text search only sees committed rows.
pest()->extend(TestCase::class)
    ->use(TruncatesCommittedRowsTrait::class)
    ->in('Mysql');

/** The next test finds the schema of the migrations again. Call it in `afterEach()`. */
function migrateAgainAfterwards(): void
{
    RefreshDatabaseState::$migrated = false;
}

// Browser axe smoke (#52) runs outside the default suite: `vendor/bin/pest tests/Browser`.
pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Browser');

pest()->browser()->timeout(10_000);

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Check whether this database connection has a keyword search driver.
 */
function skipUnlessKeywordSearchSupported(): void
{
    if (! in_array(DB::connection()->getDriverName(), ['sqlite', 'pgsql', 'mysql'], true)) {
        test()->markTestSkipped('Keyword search runs on SQLite, PostgreSQL and MySQL.');
    }
}

/**
 * Set Spatie's permissions team to an organisation (creates one when omitted).
 */
function permissionsOrganisation(?string $organisationId = null): string
{
    $organisationId ??= Organisation::factory()->create()->id;
    setPermissionsTeamId($organisationId);

    return $organisationId;
}

/**
 * Store the instance never-ingest denylist setting.
 *
 * @param  list<string>  $tokens
 */
function setIngestDenylist(array $tokens): void
{
    app(SettingsRepositoryService::class)->save([SettingsRepositoryService::INGEST_DENYLIST => $tokens]);
}

/** Store the instance switch for the in-app assistant (Settings → AI → Models). */
function setAiAssistantEnabled(bool $isEnabled): void
{
    app(SettingsRepositoryService::class)->save([SettingsRepositoryService::AI_ASSISTANT_ENABLED => $isEnabled]);
}

/**
 * Grant instance super-admin through the instance group (not a Spatie team pivot).
 */
function grantInstanceSuperAdmin(User $user): User
{
    withoutRoleFixtureActor(function () use ($user): void {
        $resolver = app(EffectivePermissionResolverService::class);
        $admin = User::query()->where('is_active', true)
            ->whereHas('groups', fn ($groups) => $groups->where('is_instance', true))
            ->get()->first(fn (User $candidate): bool => $resolver->isSuperAdmin($candidate));

        if ($admin === null) {
            app(BootstrapInstanceSuperAdminAction::class)->execute($user);
        } else {
            app(InstanceSuperAdminGroupService::class)->grant($user, $admin);
        }
    });

    return $user;
}

/** Test role fixtures are unattended provisioning even when a test is already signed in. */
function withoutRoleFixtureActor(Closure $prepare): void
{
    $guard = Auth::guard('web');
    $signedIn = $guard->hasUser() ? $guard->user() : null;
    $sessionUserId = session()->pull($guard->getName());
    $guard->forgetUser();

    try {
        $prepare();
    } finally {
        if ($sessionUserId !== null) {
            session()->put($guard->getName(), $sessionUserId);
        }
        if ($signedIn !== null) {
            $guard->setUser($signedIn);
        }
    }
}

/**
 * Assign a Spatie role in an organisation team context. Super-admin uses the instance group.
 */
function assignOrganisationRole(
    User $user,
    string|BackedEnum|Role $role,
    ?string $organisationId = null,
    bool $withPerimeter = true,
): User {
    if ($role instanceof Role) {
        $roleName = (string) $role->name;
    } elseif ($role instanceof BackedEnum) {
        $roleName = (string) $role->value;
    } else {
        $roleName = $role;
    }

    if ($roleName === RoleEnum::SuperAdmin->value) {
        return grantInstanceSuperAdmin($user);
    }

    $organisationId = permissionsOrganisation($organisationId);
    $role = $role instanceof Role ? $role : ApplicationRole::findByName($roleName);
    $roleIds = $user->roles()->allRelatedIds()->push($role->id)->map(intval(...))->unique()->values()->all();
    withoutRoleFixtureActor(fn () => app(BrainGrantGovernanceService::class)->provision(
        fn () => app(SyncResourceRolesAction::class)->execute($user, $roleIds, $organisationId, isProvisioning: true),
    ));

    if ($withPerimeter) {
        $organisation = Organisation::query()->findOrFail($organisationId);

        if (! $user->principals()->where('organisation_id', $organisationId)->exists()) {
            app(GrantOrganisationAccessAction::class)->execute($user, $organisation, BrainRoleEnum::Member);
        }
    }

    return $user;
}

/** Provision a grant through the same writer as the product, with independent fixture inputs. */
function createBrainGrant(array $attributes = [], bool $isOwner = false): BrainGrantData
{
    $principal = isset($attributes['principal_id']) ? Principal::query()->findOrFail($attributes['principal_id']) : Principal::factory()->create();
    $scopeType = $attributes['scope_type'] ?? ScopeTypeEnum::Organisation;
    $role = $attributes['role'] ?? ($isOwner ? BrainRoleEnum::Owner : BrainRoleEnum::Member);
    $visibility = $attributes['max_visibility'] ?? ($isOwner ? VisibilityEnum::Restricted : VisibilityEnum::Internal);
    $grant = new BrainGrantData(
        $attributes['scope_id'] ?? $principal->organisation_id,
        $scopeType instanceof ScopeTypeEnum ? $scopeType : ScopeTypeEnum::from($scopeType),
        $role instanceof BrainRoleEnum ? $role : BrainRoleEnum::from($role),
        $visibility instanceof VisibilityEnum ? $visibility : VisibilityEnum::from($visibility),
        $attributes['areas'] ?? [], $attributes['path_prefixes'] ?? [], $attributes['expires_at'] ?? null,
    );

    $publicId = app(BrainGrantGovernanceService::class)->provision(fn () => app(WriteBrainGrantAction::class)
        ->execute(GrantSubjectEnum::Principal, $principal->id, $principal->organisation_id, $grant, isProvisioning: true));

    return new BrainGrantData($grant->scopeId, $grant->scopeType, $grant->role, $grant->visibility,
        $grant->areas, $grant->pathPrefixes, $grant->expiresAt, $publicId);
}

/** @return Collection<int, BrainGrantData> */
function brainGrantsFor(Principal|string $principal): Collection
{
    return app(BrainGrantService::class)->availableFor(is_string($principal) ? Principal::query()->findOrFail($principal) : $principal);
}

/** @param Closure(WriteResourceGroupAction): void $mutation */
function writeGroupFixture(UserGroup $group, Closure $mutation): void
{
    $teams = app(TeamContextContract::class);
    $previous = $teams->currentId();
    $teams->switchTo($group->organisation_id);

    try {
        withoutRoleFixtureActor(fn () => app(BrainGrantGovernanceService::class)->provision(
            fn () => $mutation(app(WriteResourceGroupAction::class)),
        ));
    } finally {
        $teams->switchTo($previous);
    }
}

/** laravel-audit refuses the array store of the suite, because other processes cannot see its locks. */
function useSharedLockStore(): void
{
    config(['cache.default' => 'database']);
}

/** Keeps installation flock contention tests on the real `storage/` root while ParaTest isolates other workers. */
function useSharedUpgradeInstallationStorage(): void
{
    app()->useStoragePath(base_path('storage'));
}
