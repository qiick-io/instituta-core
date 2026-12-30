<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\Settings\Contracts\SettingsContract;

it('normalizes first-owner storage without losing settings data', function (string $storedValue, int $storedVersion, array $expectedValue): void {
    $settings = DB::table('settings');
    $settingId = $settings->insertGetId([
        'scope' => 'instance',
        'scope_id' => '',
        'group' => 'setup',
        'key' => 'first_owner',
        'value' => $storedValue,
        'value_version' => $storedVersion,
        'revision' => 17,
        'metadata' => '{"origin":"fixture"}',
        'updated_by' => (string) Str::uuid(),
        'created_at' => '2026-12-01 10:00:00',
        'updated_at' => '2026-12-02 10:00:00',
    ]);
    $setting = $settings->where('id', $settingId);
    $before = $setting->first();
    $migration = require database_path('migrations/2026_12_28_120000_normalize_first_owner_setting.php');

    $migration->up();

    $after = $setting->first();
    expect(json_decode($after->value, true, flags: JSON_THROW_ON_ERROR))->toBe($expectedValue)
        ->and((int) $after->value_version)->toBe(1);
    if ($storedValue !== 'true') {
        expect($after->value)->toBe($before->value);
    }
    expect((array) $after)->toBe([...((array) $before), 'value' => $after->value, 'value_version' => $after->value_version]);

    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $migration->up();

        expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_starts_with(strtolower($query), 'update')))->toBeEmpty();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
    expect((array) $setting->first())->toBe((array) $after);

    expect(app(SettingsContract::class)->array('first_owner'))->toBe($expectedValue);
    $this->artisan('settings:verify')->assertSuccessful();
    expect(Artisan::call('settings:export'))->toBe(0);

    $archive = tempnam(sys_get_temp_dir(), 'instituta-settings-');
    expect($archive)->toBeString();
    try {
        file_put_contents($archive, Artisan::output());
        $this->artisan('settings:import', ['file' => $archive, '--dry-run' => true])->assertSuccessful();
    } finally {
        unlink($archive);
    }
})->with([
    'legacy closure' => ['true', 1, ['is_closed' => true]],
    'current closure' => ['{ "is_closed": true }', 1, ['is_closed' => true]],
    'pending link' => ['{ "hash": "pending", "expires_at": 2000000000 }', 1, ['hash' => 'pending', 'expires_at' => 2000000000]],
    'pending link written with the retired version' => ['{ "hash": "pending", "expires_at": 2000000000 }', 2, ['hash' => 'pending', 'expires_at' => 2000000000]],
]);
