<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\User;
use App\Models\WebPushSubscription;
use App\Services\SettingsRepositoryService;
use App\Services\WebPush\VapidKeyService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Minishlink\WebPush\VAPID;
use Qiick\Settings\Contracts\SettingsContract;

require_once __DIR__.'/../../Support/web-push-helpers.php';

/** @return array{publicKey: string, privateKey: string} */
function vapidPair(): array
{
    return app(VapidKeyService::class)->pair() ?? throw new RuntimeException('No readable key pair.');
}

it('creates the pair on first use, stores it encrypted and shows only the public key', function (): void {
    $this->withoutVite();
    $query = DB::table('settings')->where('key', VapidKeyService::SETTING_KEY);
    expect($query->count())->toBe(0);

    $page = $this->actingAs(User::factory()->create())->get(route('profile.edit'));

    $pair = vapidPair();
    expect(VAPID::validate(['subject' => 'https://brain.example', ...$pair]))->toBeArray()->and(vapidPair())->toBe($pair);
    $page->assertInertia(fn (Assert $inertia) => $inertia->where('phoneNotifications.publicKey', $pair['publicKey']))->assertDontSee($pair['privateKey']);
    $stored = json_encode($query->sole(), JSON_THROW_ON_ERROR);
    expect($stored)->not->toContain($pair['privateKey'])->not->toContain($pair['publicKey']);
});

it('creates no pair while push is off', function (): void {
    $this->withoutVite();
    app(SettingsRepositoryService::class)->setMany([SettingsRepositoryService::PUSH_ENABLED => false]);
    $this->actingAs(User::factory()->create())->get(route('profile.edit'))->assertOk();
    expect(DB::table('settings')->where('key', VapidKeyService::SETTING_KEY)->count())->toBe(0);
});

it('keeps the pair another request stored first', function (): void {
    $winner = null;
    $real = app(SettingsContract::class);
    $settings = Mockery::mock(SettingsContract::class);
    $settings->shouldReceive('secret')->once()->andReturnUsing(function () use (&$winner): null {
        // The other request stores its pair right after this one found none.
        $winner = vapidPair();

        return null;
    });
    $settings->shouldReceive('secret')->andReturnUsing(fn (string $key) => $real->secret($key));
    $settings->shouldReceive('set')->once()->andReturnUsing(fn (array $values, $scope = null, ?int $expectedRevision = null) => $real->set($values, $scope, $expectedRevision));

    expect((new VapidKeyService($settings))->pair())->toBe($winner)->not->toBeNull();
});

it('does not replace a pair it cannot read', function (): void {
    vapidPair();
    $query = DB::table('settings')->where('key', VapidKeyService::SETTING_KEY);
    $query->update(['value' => json_encode('unreadable')]);

    expect(app(VapidKeyService::class)->pair())->toBeNull()->and($query->value('value'))->toBe('"unreadable"');
    // Rotating repairs it.
    $this->artisan('instituta:rotate-push-keys', ['--force' => true])->assertSuccessful();
    expect(vapidPair())->toBeArray();
});

it('replaces the pair and ends every registration, without printing a key', function (): void {
    $before = vapidPair();
    registeredPhone(User::factory()->create());

    $this->artisan('instituta:rotate-push-keys')->expectsConfirmation('Every person must register their phone again. Continue?', 'no')->assertFailed();
    expect(vapidPair())->toBe($before)->and(WebPushSubscription::query()->count())->toBe(1);

    $this->artisan('instituta:rotate-push-keys', ['--force' => true])
        ->expectsOutput('Push keys replaced. Phone registrations ended: 1.')->assertSuccessful();
    $entry = Activity::query()->where('event', 'web_push.keys_rotated')->sole()->toJson();
    expect(vapidPair()['publicKey'])->not->toBe($before['publicKey'])->and(WebPushSubscription::query()->count())->toBe(0)
        ->and($entry)->not->toContain(vapidPair()['privateKey']);
});
