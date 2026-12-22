<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\User;
use App\Services\ActivityRetentionService;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Inertia\Testing\AssertableInertia;
use Qiick\Audit\Audit;

beforeEach(fn () => useSharedLockStore());

/** The logging action always stamps the current time, so the age is set afterwards. */
function loggedActivity(string $logName, int $ageInDays): void
{
    activity($logName)->log("{$logName}-{$ageInDays}");
    DB::table('activity_log')->where('description', "{$logName}-{$ageInDays}")->update(['created_at' => now('UTC')->subDays($ageInDays)]);
}

it('prunes with the saved policy and records the result', function (): void {
    // The entry limit needs a purge outside the test transaction; the next test covers its wiring.
    app(SettingsRepositoryService::class)->save([
        'activity_retention_days' => 500, 'activity_retention_keep_latest' => 1, 'activity_retention_max_entries' => null,
    ]);

    foreach (['default' => [1, 400, 501, 900], 'quiet' => [600, 700], 'auth' => [1, 600, 731]] as $logName => $ages) {
        foreach ($ages as $age) {
            loggedActivity($logName, $age);
        }
    }
    loggedActivity('default', 800);
    DB::table('activity_log')->where('description', 'default-800')->update(['retain_until' => now('UTC')->addDay()]);

    $this->artisan('instituta:prune-activity')->assertSuccessful();

    expect(Activity::query()->orderBy('description')->pluck('description')->all())
        ->toBe(['auth-1', 'auth-600', 'default-1', 'default-400', 'default-800', 'quiet-600'])
        ->and(app(ActivityRetentionService::class)->status()['last_purge'])->toMatchArray(['is_successful' => true, 'deleted' => 4, 'excess' => 0]);
});

it('gives the package the saved limits without raising its minimum ages', function (): void {
    app(SettingsRepositoryService::class)->save([
        'activity_retention_days' => 500, 'activity_retention_keep_latest' => 20, 'activity_retention_max_entries' => 300,
    ]);
    loggedActivity('default', 1);
    loggedActivity('auth', 1);

    app(ActivityRetentionService::class)->applyPolicy();

    expect(Audit::retentionPolicy('default'))->toMatchObject(['keepLatest' => 20, 'minimumAgeDays' => 365, 'maxAgeDays' => 500, 'totalMaxRows' => 300])
        ->and(Audit::retentionPolicy('auth'))->toMatchObject(['minimumAgeDays' => 730, 'maxAgeDays' => 730]);
});

it('does not apply the default entry limit to an instance that keeps activity for longer', function (): void {
    expect(app(SettingsRepositoryService::class)->activityMaxEntries())->toBe(40_000);

    app(SettingsRepositoryService::class)->save(['activity_retention_days' => 1000]);
    expect(app(SettingsRepositoryService::class)->activityMaxEntries())->toBeNull();

    app(SettingsRepositoryService::class)->save(['activity_retention_max_entries' => 500]);
    expect(app(SettingsRepositoryService::class)->activityMaxEntries())->toBe(500);
});

it('records a failed purge and reports the lock store as not ready', function (): void {
    Exceptions::fake();
    config(['cache.default' => 'array']);

    $this->artisan('instituta:prune-activity')->assertFailed();

    $retention = app(ActivityRetentionService::class);
    expect($retention->status()['last_purge'])->toMatchArray(['is_successful' => false, 'deleted' => 0])
        ->and($retention->readiness())->toMatchArray(['is_ready' => false])
        ->and($retention->readiness()['message'])->toContain('CACHE_STORE');
});

it('shows the protections, the last purge and the readiness on the general settings page', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->artisan('instituta:prune-activity');

    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()))->get(route('instance.edit'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('instance.activity_retention_keep_latest', 2000)
            ->where('instance.activity_retention_max_entries', 40_000)
            ->where('activityRetention.minimum_days', 365)
            ->where('activityRetention.security_minimum_days', 730)
            ->has('activityRetention.last_purge.at')
            ->missing('activityRetentionReadiness')
            ->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('activityRetentionReadiness', ['is_ready' => true, 'message' => null])));
});
