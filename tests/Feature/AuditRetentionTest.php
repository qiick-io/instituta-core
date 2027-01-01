<?php

declare(strict_types=1);

use App\Actions\PurgeActivityAction;
use App\Models\Activity;
use App\Models\User;
use App\Services\ActivityRetentionService;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Qiick\Audit\Audit;

uses(WithConsoleEvents::class);

beforeEach(function (): void {
    useSharedLockStore();
    // The package defaults, also when a developer's own .env keeps the visitor details.
    config(['audit.retention' => []]);
});

/** The logging action always stamps the current time, so the age is set afterwards. */
function loggedActivity(string $logName, int $ageInDays): void
{
    activity($logName)->log("{$logName}-{$ageInDays}");
    DB::table('activity_log')->where('description', "{$logName}-{$ageInDays}")->update(['created_at' => now('UTC')->subDays($ageInDays)]);
}

it('purges with the saved policy: maximum age, newest entries, security minimum and legal holds', function (): void {
    // A live purge with an entry limit refuses to run inside the test transaction; the dry run below covers it.
    app(SettingsRepositoryService::class)->save([
        'activity_retention_days' => 500, 'activity_keep_latest' => 1, 'activity_max_rows' => null,
    ]);

    foreach (['default' => [1, 400, 501, 900], 'quiet' => [600, 700], 'auth' => [1, 600, 731]] as $logName => $ages) {
        foreach ($ages as $age) {
            loggedActivity($logName, $age);
        }
    }
    loggedActivity('default', 800);
    DB::table('activity_log')->where('description', 'default-800')->update(['retain_until' => now('UTC')->addDay()]);

    $this->artisan('audit:prune')->expectsOutputToContain('Purged 3 general rows and 1 security rows.')->assertSuccessful();

    expect(Activity::query()->orderBy('description')->pluck('description')->all())
        ->toBe(['auth-1', 'auth-600', 'default-1', 'default-400', 'default-800', 'quiet-600']);
});

it('gives the package the saved limits without raising its minimum ages', function (): void {
    app(SettingsRepositoryService::class)->save([
        'activity_retention_days' => 500, 'activity_keep_latest' => 20, 'activity_max_rows' => 300,
    ]);
    app(ActivityRetentionService::class)->applyPolicy();

    expect(Audit::retentionPolicy('default'))->toMatchObject(['keepLatest' => 20, 'minimumAgeDays' => 365, 'maxAgeDays' => 500, 'totalMaxRows' => 300])
        ->and(Audit::retentionPolicy(null))->toMatchObject(['maxAgeDays' => 500])
        ->and(Audit::retentionPolicy('a log without entries'))->toMatchObject(['maxAgeDays' => 500])
        ->and(Audit::retentionPolicy('auth'))->toMatchObject(['minimumAgeDays' => 730, 'maxAgeDays' => 730]);
});

it('keeps the other retention settings of the package when it applies the saved policy', function (): void {
    config(['audit.retention' => ['context_keys' => []]]);

    app(ActivityRetentionService::class)->applyPolicy();

    expect(config('audit.retention'))->toMatchArray(['context_keys' => [], 'keep_latest' => 2000]);
});

it('removes the visitor details from kept entries past the longer of the maximum age and 730 days', function (int $maximumAge, int $youngerAge, int $olderAge): void {
    app(SettingsRepositoryService::class)->save(['activity_retention_days' => $maximumAge, 'activity_max_rows' => null]);
    $details = ['ip' => '192.0.2.1', 'user_agent' => 'Browser', 'identifier_hash' => 'pseudonym', 'reason' => 'kept'];
    foreach (['default', 'auth'] as $logName) {
        loggedActivity($logName, $youngerAge);
        loggedActivity($logName, $olderAge);
        loggedActivity($logName, $olderAge + 1);
        DB::table('activity_log')->where('description', $logName.'-'.($olderAge + 1))->update(['retain_until' => now('UTC')->addYear()]);
    }
    DB::table('activity_log')->update(['properties' => json_encode($details)]);

    app(PurgeActivityAction::class)->execute();

    $properties = static fn (string $description): array => json_decode((string) DB::table('activity_log')->where('description', $description)->value('properties'), true);
    foreach (['default', 'auth'] as $logName) {
        // toEqual: MySQL does not keep the key order of a JSON object.
        expect($properties("{$logName}-{$youngerAge}"))->toEqual($details)
            ->and($properties($logName.'-'.($olderAge + 1)))->toEqual($details)
            ->and($properties("{$logName}-{$olderAge}"))->toBe(['reason' => 'kept']);
    }
    expect(app(ActivityRetentionService::class)->lastPurge())->toMatchArray(['deletedRows' => 0, 'clearedRows' => 2]);
})->with(['the 730 days' => [365, 700, 760], 'a longer maximum age' => [1000, 900, 1100]]);

it('keeps the visitor details of old entries only when AUDIT_KEEP_VISITOR_DETAILS is true', function (?string $value, array $remaining): void {
    $environment = Env::getRepository();
    // A developer's own .env may set the variable.
    $value === null ? $environment->clear('AUDIT_KEEP_VISITOR_DETAILS') : $environment->set('AUDIT_KEEP_VISITOR_DETAILS', $value);

    try {
        config(['audit.retention' => (require config_path('audit.php'))['retention']]);
    } finally {
        $environment->clear('AUDIT_KEEP_VISITOR_DETAILS');
    }
    app(SettingsRepositoryService::class)->save(['activity_max_rows' => null]);
    loggedActivity('auth', 760);
    DB::table('activity_log')->where('description', 'auth-760')->update(['properties' => json_encode([
        'ip' => '192.0.2.1', 'user_agent' => 'Browser', 'identifier' => 'typed-name', 'reason' => 'kept',
    ])]);

    app(PurgeActivityAction::class)->execute();

    $properties = DB::table('activity_log')->where('description', 'auth-760')->value('properties');
    expect(array_keys(json_decode((string) $properties, true)))->toEqualCanonicalizing($remaining);
})->with([
    'unset' => [null, ['reason']],
    'false' => ['false', ['reason']],
    'true' => ['true', ['ip', 'user_agent', 'identifier', 'reason']],
]);

it('gives no preview when the count fails, and restores the configuration', function (): void {
    $configured = config('audit');
    DB::connection()->beforeExecuting(static function (string $query): void {
        if (str_starts_with($query, 'select distinct')) {
            throw new QueryException('purge', $query, [], new PDOException('statement timeout'));
        }
    });

    expect(app(ActivityRetentionService::class)->preview(['activity_retention_days' => 400, 'activity_keep_latest' => 0, 'activity_max_rows' => null]))->toBeNull()
        ->and(config('audit'))->toBe($configured);
});

it('keeps older entries without a log name until the saved age, in the chain of their organisation', function (?string $logName): void {
    app(SettingsRepositoryService::class)->save(['activity_retention_days' => 500, 'activity_keep_latest' => 0, 'activity_max_rows' => null]);
    $organisationId = (string) Str::uuid7();

    foreach ([400, 501] as $ageInDays) {
        DB::table('activity_log')->insert([
            'public_id' => (string) Str::uuid7(), 'log_name' => $logName, 'description' => "unnamed-{$ageInDays}",
            'organisation_id' => $organisationId, 'created_at' => now('UTC')->subDays($ageInDays),
        ]);
    }

    (require database_path('migrations/2026_12_22_210000_adopt_audit_activity_log_schema.php'))->up();

    $this->artisan('audit:prune')->assertSuccessful();

    $kept = DB::table('activity_log')->where('organisation_id', $organisationId)->sole();
    expect($kept->description)->toBe('unnamed-400')
        ->and($kept->log_name)->toBe('default')
        ->and($kept->chain_key)->toBe($organisationId);
})->with([null, '', '  ']);

it('writes nothing in a preview, even with older entries under legal hold', function (): void {
    DB::table('activity_log')->insert([
        'public_id' => (string) Str::uuid7(), 'log_name' => null, 'description' => 'older', 'organisation_id' => (string) Str::uuid7(),
        'chain_key' => null, 'created_at' => now('UTC')->subDays(900), 'retain_until' => now('UTC')->addYear(),
    ]);
    loggedActivity('default', 900);
    $before = DB::table('activity_log')->get();

    $this->artisan('audit:prune', ['--dry-run' => true])->assertSuccessful();

    expect(DB::table('activity_log')->get())->toEqual($before);
});

it('lets a backlog the size of production through and refuses a larger one, with or without sealed history', function (bool $hasSealedHistory): void {
    $addBacklog = static fn (int $rows): bool => DB::table('activity_log')->insert(array_map(static fn (): array => [
        'public_id' => (string) Str::uuid7(), 'log_name' => 'default', 'description' => 'backlog', 'created_at' => now('UTC')->subHour(),
    ], range(1, $rows)));
    $unsealed = static fn (): int => DB::table('activity_log')->whereNull('content_hash')->count();

    if ($hasSealedHistory) {
        $addBacklog(3);
        $this->artisan('audit:seal')->assertSuccessful();
    }

    Process::fake();
    // 606 rows need 2 MB, rounded up.
    $addBacklog(606);
    config(['instituta.activity_retention.seal_max_megabytes' => 1]);
    expect(fn () => $this->artisan('audit:seal')->run())->toThrow(RuntimeException::class, 'INSTITUTA_ACTIVITY_SEAL_MAX_MB')
        ->and($unsealed())->toBe(606);
    $this->artisan('instituta:upgrade', ['--no-migrate' => true])->expectsOutputToContain('INSTITUTA_ACTIVITY_SEAL_MAX_MB')->assertFailed();

    config(['instituta.activity_retention.seal_max_megabytes' => 100]);
    app(ActivityRetentionService::class)->assertRoomForSeal();
    $this->artisan('audit:seal')->assertSuccessful();
    expect($unsealed())->toBe(0);
})->with(['untouched log' => false, 'sealed history' => true]);

it('does not apply the default entry limit to an instance that keeps activity for longer', function (): void {
    expect(app(SettingsRepositoryService::class)->activityMaxRows())->toBe(25_000);

    app(SettingsRepositoryService::class)->save(['activity_retention_days' => 1000]);
    expect(app(SettingsRepositoryService::class)->activityMaxRows())->toBeNull();

    app(SettingsRepositoryService::class)->save(['activity_max_rows' => 500]);
    expect(app(SettingsRepositoryService::class)->activityMaxRows())->toBe(500);
});

it('passes the entry limit to the purge', function (): void {
    app(SettingsRepositoryService::class)->save(['activity_max_rows' => 1]);
    loggedActivity('default', 1);
    loggedActivity('auth', 1);

    $this->artisan('audit:prune', ['--dry-run' => true])->expectsOutputToContain('(cap 1)')->assertSuccessful();
});

it('schedules one daily purge and shows its result with the limits and the readiness', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()));

    $this->get(route('instance.edit'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('instance.activity_keep_latest', 2000)
        ->where('instance.activity_max_rows', 25_000)
        ->where('activityRetention', [
            'minimumAgeDays' => 365,
            'securityMinimumAgeDays' => 730,
            'securityLogNames' => ['auth', 'security', 'access', 'api-keys'],
            'lastPurge' => null,
        ])
        ->missing('activityRetentionReadiness')
        ->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('activityRetentionReadiness.isReady', true)));

    $purge = collect(app(Schedule::class)->events())->sole(fn ($event): bool => $event->description === 'activity:purge');
    expect($purge->expression)->toBe('0 3 * * *')->and($purge->timezone)->toBe('UTC')
        ->and($purge->onOneServer)->toBeTrue()->and($purge->withoutOverlapping)->toBeTrue();

    // A live purge with an entry limit refuses to run inside the test transaction (tests/Mysql covers it).
    app(SettingsRepositoryService::class)->save(['activity_keep_latest' => 0, 'activity_max_rows' => null]);
    loggedActivity('default', 400);
    loggedActivity('auth', 731);
    $purge->run(app());
    $this->get(route('instance.edit'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('activityRetention.lastPurge.isSuccessful', true)
        ->where('activityRetention.lastPurge.deletedRows', 2)
        ->where('activityRetention.lastPurge.isOverLimit', false));

    config(['cache.default' => 'array']);
    expect(fn () => app(PurgeActivityAction::class)->execute())->toThrow(InvalidArgumentException::class, 'CACHE_STORE');

    $this->get(route('instance.edit'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('activityRetention.lastPurge.isSuccessful', false)
        ->where('activityRetention.lastPurge.deletedRows', null)
        ->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred
            ->where('activityRetentionReadiness.isReady', false)
            ->where('activityRetentionReadiness.message', fn (string $message): bool => str_contains($message, 'CACHE_STORE'))));
});

it('records a purge that skipped a damaged audit chain as failed and keeps purging the healthy ones', function (): void {
    app(SettingsRepositoryService::class)->save(['activity_keep_latest' => 0, 'activity_max_rows' => null]);
    loggedActivity('default', 900);
    DB::table('audit_chain_evidence')->insert([
        'activity_table' => 'activity_log', 'chain_partition' => 'damaged-organisation', 'first_position' => 1, 'last_position' => 1,
        'content_hash' => 'fixture', 'created_at' => now('UTC'), 'kind' => 'historical-break', 'digest' => 'fixture',
    ]);

    expect(fn () => app(PurgeActivityAction::class)->execute())->toThrow(RuntimeException::class, 'damaged-organisation');

    expect(DB::table('activity_log')->where('description', 'default-900')->exists())->toBeFalse()
        ->and(app(ActivityRetentionService::class)->lastPurge())->toMatchArray(['isSuccessful' => false, 'deletedRows' => 1])
        ->and(Activity::query()->where('event', PurgeActivityAction::EVENT)->latest('id')->value('properties')->get('failed_chains'))->toBe(['damaged-organisation']);
});

it('logs only safe database metadata when recording the purge outcome fails', function (): void {
    app(SettingsRepositoryService::class)->save(['activity_max_rows' => null]);
    Log::spy();
    DB::connection()->beforeExecuting(static function (string $query, array $bindings): void {
        if (in_array('Activity log purged', $bindings, true)) {
            $driver = new PDOException('Driver error containing contact@example.test');
            $driver->errorInfo = ['HY000', 1028, $driver->getMessage()];

            throw new RuntimeException('Audit insert failed', previous: new QueryException('testing', $query, $bindings, $driver));
        }
    });

    app(PurgeActivityAction::class)->execute();

    Log::shouldHaveReceived('error')->once()->with('The outcome of the activity purge could not be recorded.', [
        'exception_class' => QueryException::class, 'exception_code' => 'HY000', 'driver_code' => 1028,
    ]);
});

it('retains the purge outcome in the application log when the audit entry cannot be written', function (): void {
    app(SettingsRepositoryService::class)->save(['activity_keep_latest' => 0, 'activity_max_rows' => null]);
    loggedActivity('default', 900);
    $failure = new RuntimeException('Unable to write the activity entry.');
    Activity::creating(static function (Activity $activity) use ($failure): void {
        if ($activity->event === PurgeActivityAction::EVENT) {
            throw $failure;
        }
    });

    Log::shouldReceive('error')->once()->with('The outcome of the activity purge could not be recorded.', [
        'is_successful' => true,
        'deleted_rows' => 1,
        'cleared_rows' => 0,
        'is_over_limit' => false,
        'has_remaining_work' => false,
        'failed_chains' => [],
        'exception' => $failure,
    ]);

    app(PurgeActivityAction::class)->execute();
});
