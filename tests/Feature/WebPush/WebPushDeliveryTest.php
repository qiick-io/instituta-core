<?php

declare(strict_types=1);

use App\Enums\WebPushResultEnum;
use App\Jobs\SendWebPushJob;
use App\Models\User;
use App\Models\WebPushSubscription;
use App\Services\SettingsRepositoryService;
use App\Services\WebPush\WebPushService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Log;
use Jose\Component\Core\JWK;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Encryption;

require_once __DIR__.'/../../Support/web-push-helpers.php';

beforeEach(function (): void {
    configureWebPush();
    $this->user = User::factory()->create(['locale' => 'it']);
    $this->phone = registeredPhone($this->user);
});

it('encrypts the example of RFC 8291 to the published bytes', function (): void {
    $decode = static fn (string $value): string => (string) base64_decode(strtr($value, '-_', '+/'), true);
    $point = $decode(INSTANCE_PUBLIC_KEY);
    $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $sender = new JWK(['kty' => 'EC', 'crv' => 'P-256', 'd' => INSTANCE_PRIVATE_KEY, 'x' => $encode(substr($point, 1, 32)), 'y' => $encode(substr($point, 33))]);
    $salt = $decode('DGv6ra1nlYgDCS1FRnbzlw');

    $encrypted = Encryption::deterministicEncrypt(
        Encryption::padPayload('When I grow up, I want to be a watermelon', 0, ContentEncoding::aes128gcm),
        PHONE_PUBLIC_KEY, PHONE_AUTH, ContentEncoding::aes128gcm, [$sender], $salt,
    );

    expect($encode(Encryption::getContentCodingHeader($salt, $point, ContentEncoding::aes128gcm).$encrypted['cipherText']))
        ->toBe('DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN');
});

it('sends an encrypted message through the outbound guard, in the language of the person', function (): void {
    $services = fakePushServices();

    SendWebPushJob::dispatchSync($this->phone->id);

    $services->assertSentCount(1);
    $services->assertSent(function (Request $request, $response): bool {
        preg_match('/\Avapid t=([^,]+), k=(.+)\z/', $request->header('Authorization')[0], $vapid);
        $claims = json_decode((string) base64_decode(strtr(explode('.', $vapid[1])[1], '-_', '+/'), true), true);
        $message = readPushMessage($request);

        expect($request->url())->toBe(PHONE_ENDPOINT)->and($request->header('Urgency'))->toBe(['high'])->and($request->header('TTL'))->toBe(['300'])
            ->and($request->header('Content-Encoding'))->toBe(['aes128gcm'])
            ->and($vapid[2])->toBe(INSTANCE_PUBLIC_KEY)
            ->and($claims['aud'])->toBe('https://fcm.googleapis.com')->and($claims['sub'])->toBe('https://brain.example')
            ->and($claims['exp'])->toBeLessThanOrEqual(time() + 43_200)
            // No address, no identifier and not the declarative format, which browsers would act on by themselves.
            ->and($message)->toBe(['title' => 'Le notifiche funzionano su questo telefono', 'body' => 'Tocca per aprire le impostazioni delle notifiche.']);

        return true;
    });
    expect($this->phone->refresh()->last_success_at)->not->toBeNull();
});

it('forgets a phone the push service no longer knows', function (int $status): void {
    fakePushServices($status);
    SendWebPushJob::dispatchSync($this->phone->id);
    expect(WebPushSubscription::query()->count())->toBe(0);
})->with([404, 410]);

it('tries again only when a later attempt can help', function (int $status, WebPushResultEnum $result): void {
    fakePushServices($status, headers: ['Location' => 'https://push.example/stolen']);
    expect(app(WebPushService::class)->send($this->phone, ['title' => 'T', 'body' => 'B'], 60))->toBe($result);
})->with([
    [429, WebPushResultEnum::Retry], [503, WebPushResultEnum::Retry], [403, WebPushResultEnum::Refused],
    // A redirect is never followed.
    [302, WebPushResultEnum::Refused], [307, WebPushResultEnum::Refused],
]);

it('checks the address again when it sends', function (string $endpoint, string $address): void {
    $services = fakePushServices(address: $address);
    $this->phone->forceFill(['endpoint' => $endpoint])->save();

    expect(app(WebPushService::class)->send($this->phone, ['title' => 'T', 'body' => 'B'], 60))->toBe(WebPushResultEnum::Refused);
    $services->assertNothingSent();
})->with([
    'another host' => ['https://push.example/1', '93.184.215.14'],
    'another port' => ['https://fcm.googleapis.com:8443/1', '93.184.215.14'],
    'plain HTTP' => ['http://fcm.googleapis.com/1', '93.184.215.14'],
    'a known name that resolves to an internal address' => [PHONE_ENDPOINT, '10.0.0.2'],
]);

it('never logs the address, the keys or the text', function (): void {
    fakePushServices(403);
    $lines = [];
    Log::listen(function ($event) use (&$lines): void {
        $lines[] = json_encode([$event->message, $event->context], JSON_THROW_ON_ERROR);
    });

    app(WebPushService::class)->send($this->phone, ['title' => 'Secret text', 'body' => 'B'], 60);
    // A point that is not on the curve makes the library throw with the key in its trace.
    $this->phone->forceFill(['p256dh' => 'B'.str_repeat('A', 86)])->save();
    app(WebPushService::class)->send($this->phone, ['title' => 'Secret text', 'body' => 'B'], 60);

    expect($lines)->toHaveCount(2);
    foreach ($lines as $line) {
        expect($line)->not->toContain('phone-1')->not->toContain(PHONE_PUBLIC_KEY)->not->toContain(PHONE_AUTH)->not->toContain('Secret text');
    }
    expect(serialize(new SendWebPushJob($this->phone->id)))->not->toContain('phone-1');
});

it('sends nothing once push is off, the person is inactive or the phone is gone', function (Closure $change): void {
    $services = fakePushServices();
    $change($this->phone, $this->user);
    SendWebPushJob::dispatchSync($this->phone->id);
    $services->assertNothingSent();
})->with([
    'off' => [fn () => app(SettingsRepositoryService::class)->setMany([SettingsRepositoryService::PUSH_ENABLED => false])],
    'inactive' => [fn ($phone, User $user) => User::query()->whereKey($user->id)->toBase()->update(['is_active' => false])],
    'removed' => [fn (WebPushSubscription $phone) => $phone->delete()],
]);
