<?php

declare(strict_types=1);

use App\Services\SetupTokenService;
use Illuminate\Support\Facades\DB;
use Qiick\Settings\Contracts\SettingsContract;

it('restores a pre-upgrade archive without changing the original or other values', function (string $legacyValue, int $legacyVersion, array $expected): void {
    // Frozen version-2 export format. Metadata can contain numbers outside PHP's integer range.
    $metadata = '{"number":123456789012345678901234567890}';
    $archive = '{"version":2,"settings":['
        .'{"scope":"instance","scope_id":"","organisation_id":null,"group":"app","key":"login_max_attempts","value":7,"encryption":null,"value_version":1,"revision":9,"metadata":'.$metadata.',"created_at":"2026-12-01 10:00:00","updated_at":"2026-12-02 10:00:00"},'
        .'{"scope":"instance","scope_id":"","organisation_id":null,"group":"setup","key":"first_owner","value":'.$legacyValue.',"encryption":null,"value_version":'.$legacyVersion.',"revision":17,"metadata":null,"created_at":"2026-12-01 10:00:00","updated_at":"2026-12-02 10:00:00"}]}';
    $file = tempnam(sys_get_temp_dir(), 'instituta-settings-test-');
    expect($file)->toBeString();

    try {
        file_put_contents($file, $archive);

        $this->artisan('settings:import', ['file' => $file, '--dry-run' => true])->assertFailed();
        $this->artisan('instituta:settings-import', ['file' => $file, '--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseCount('settings', 0);
        $this->artisan('instituta:settings-import', ['file' => $file])->assertSuccessful();

        expect(file_get_contents($file))->toBe($archive)
            ->and(app(SettingsContract::class)->array('first_owner'))->toBe($expected)
            ->and(app(SettingsContract::class)->int('login_max_attempts'))->toBe(7)
            ->and(app(SetupTokenService::class)->isClosed())->toBe($expected['is_closed'] ?? false);

        $this->assertDatabaseHas('settings', ['key' => 'first_owner', 'value_version' => 1, 'revision' => 17, 'updated_at' => '2026-12-02 10:00:00']);
        if (DB::getDriverName() === 'sqlite') {
            expect(DB::table('settings')->where('key', 'login_max_attempts')->value('metadata'))->toBe($metadata);
        }
        $this->artisan('settings:verify')->assertSuccessful();
    } finally {
        unlink($file);
    }
})->with([
    'legacy boolean closure' => ['true', 1, ['is_closed' => true]],
    'pending link at the retired value version' => ['{"hash":"pending","expires_at":2000000000}', 2, ['hash' => 'pending', 'expires_at' => 2000000000]],
]);

it('refuses to rewrite a nested lookalike instead of the real first-owner row', function (): void {
    $legacyRow = '{"scope":"instance","scope_id":"","organisation_id":null,"group":"setup","key":"first_owner","value":true,"encryption":null,"value_version":1,"revision":1,"metadata":null,"created_at":"2026-12-01 10:00:00","updated_at":"2026-12-01 10:00:00"}';
    $archive = '{"version":2,"extra":'.$legacyRow.',"settings":[{ '.substr($legacyRow, 1).']}';
    $file = tempnam(sys_get_temp_dir(), 'instituta-settings-test-');
    expect($file)->toBeString();

    try {
        file_put_contents($file, $archive);

        $this->artisan('instituta:settings-import', ['file' => $file])
            ->expectsOutput('This settings archive could not be converted. Use the original export or follow the upgrade guide.')
            ->assertFailed();
        $this->assertDatabaseCount('settings', 0);
        expect(file_get_contents($file))->toBe($archive);
    } finally {
        unlink($file);
    }
});
