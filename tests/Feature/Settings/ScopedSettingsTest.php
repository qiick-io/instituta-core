<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\Organisation;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Qiick\Access\Contracts\TwoFactorPolicyContract;
use Qiick\Settings\Events\OrganisationSettingsDeletedEvent;

/**
 * Fleet core schema: settings are scoped; instance rows use scope_id='' so the
 * unique index refuses duplicates on PostgreSQL and MySQL (signaculum-core #205).
 */
test('settings table has the scoped shape', function (): void {
    expect(Schema::hasColumns('settings', ['scope', 'scope_id', 'group', 'key', 'value']))->toBeTrue();
});

test('settings repository stores instance keys under scope instance and empty scope_id', function (): void {
    $settings = app(SettingsRepositoryService::class);
    $settings->setMany(['app_name' => 'Scoped Instance', 'login_max_attempts' => 7]);

    expect($settings->all()['app_name'])->toBe('Scoped Instance')
        ->and($settings->all()['login_max_attempts'])->toBe(7);

    $row = Setting::query()
        ->where('scope', SettingsRepositoryService::SCOPE_INSTANCE)
        ->where('scope_id', SettingsRepositoryService::SCOPE_ID_INSTANCE)
        ->where('group', SettingsRepositoryService::GROUP_APP)
        ->where('key', 'app_name')
        ->first();

    expect($row)->not->toBeNull()
        ->and($row?->scope_id)->toBe('')
        ->and($row?->value)->toBe('Scoped Instance');
});

test('a duplicate instance key is refused on postgresql and mysql', function (): void {
    if (! in_array(DB::getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Duplicate empty-string uniqueness is checked on PostgreSQL, MySQL and MariaDB.');
    }

    Setting::query()->create([
        'scope' => SettingsRepositoryService::SCOPE_INSTANCE,
        'scope_id' => SettingsRepositoryService::SCOPE_ID_INSTANCE,
        'group' => SettingsRepositoryService::GROUP_APP,
        'key' => 'app_name',
        'value' => 'first',
    ]);

    expect(fn () => Setting::query()->create([
        'scope' => SettingsRepositoryService::SCOPE_INSTANCE,
        'scope_id' => SettingsRepositoryService::SCOPE_ID_INSTANCE,
        'group' => SettingsRepositoryService::GROUP_APP,
        'key' => 'app_name',
        'value' => 'second',
    ]))->toThrow(QueryException::class);
});

test('settings archives export decoded values from Instituta settings', function (): void {
    app(SettingsRepositoryService::class)->setMany([
        'login_max_attempts' => 7,
        SettingsRepositoryService::INGEST_DENYLIST => ['example'],
    ]);

    expect(Artisan::call('settings:export'))->toBe(0);
    $values = array_column(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['settings'], 'value', 'key');

    expect($values)->toBe([
        'login_max_attempts' => 7,
        SettingsRepositoryService::INGEST_DENYLIST => ['example'],
    ]);
});

test('organisation deletion erases its settings and audits only the identifiers and count', function (): void {
    Event::fake([OrganisationSettingsDeletedEvent::class]);
    $organisation = Organisation::factory()->create();
    $otherOrganisation = Organisation::factory()->create();
    $timestamp = now();

    foreach ([$organisation, $otherOrganisation] as $owner) {
        DB::table('settings')->insert([
            'scope' => 'organisation',
            'scope_id' => $owner->id,
            'organisation_id' => $owner->id,
            'group' => 'app',
            'key' => 'app_name',
            'value' => json_encode('private setting'),
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
    }

    Activity::creating(static function (Activity $activity) use ($organisation): void {
        if ($activity->event === 'organisation_settings_deleted') {
            expect(Organisation::query()->whereKey($organisation->id)->exists())->toBeTrue()
                ->and(DB::table('settings')->where('organisation_id', $organisation->id)->exists())->toBeFalse();
        }
    });

    $organisation->delete();

    $this->assertModelMissing($organisation);
    $this->assertDatabaseMissing('settings', ['organisation_id' => $organisation->id]);
    $this->assertDatabaseHas('settings', ['organisation_id' => $otherOrganisation->id]);
    Event::assertDispatched(fn (OrganisationSettingsDeletedEvent $event): bool => $event->organisationId === $organisation->id && $event->deletedRows === 1);
    $audit = Activity::query()->where('event', 'organisation_settings_deleted')->sole();
    expect($audit->properties->get('organisation_id'))->toBe($organisation->id)
        ->and($audit->properties->get('deleted_count'))->toBe(1)
        ->and($audit->properties->toJson())->not->toContain('private setting');
});

test('a queued job reads the values another process saved after the previous job', function (): void {
    $settings = app(SettingsRepositoryService::class);
    $settings->setMany(['app_name' => 'Before', 'two_factor_required' => false]);
    $user = User::factory()->create();

    expect($settings->appName())->toBe('Before')
        ->and(app(TwoFactorPolicyContract::class)->isRequired($user))->toBeFalse();

    DB::table('settings')->where('key', 'app_name')->update(['value' => json_encode('After', JSON_THROW_ON_ERROR)]);
    DB::table('settings')->where('key', 'two_factor_required')->update(['value' => 'true']);
    // The queue worker does this before every job.
    app()->forgetScopedInstances();

    expect(app(SettingsRepositoryService::class)->appName())->toBe('After')
        ->and(app(TwoFactorPolicyContract::class)->isRequired($user))->toBeTrue();
});
