<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\WebPushSubscription;
use App\Services\WebPush\PushServiceClientService;
use App\Services\WebPush\VapidKeyService;
use App\Services\WebPush\WebPushService;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Jose\Component\Core\JWK;
use Jose\Component\Core\Util\ECKey;
use Qiick\Outbound\Http\OutboundHttpStackData;
use Qiick\Outbound\Testing\FakeHostResolver;
use Qiick\Outbound\Testing\FakeOutboundHttpFactory;
use Qiick\Settings\Contracts\SettingsContract;

/** The receiver of the example in RFC 8291, appendix A. */
const PHONE_PUBLIC_KEY = 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4';
const PHONE_PRIVATE_KEY = 'q1dXpw3UpT5VOmu_cf_v6ih07Aems3njxI-JWgLcM94';
const PHONE_AUTH = 'BTBZMqHH6r4Tts7J_aSIgg';
const PHONE_ENDPOINT = 'https://fcm.googleapis.com/fcm/send/phone-1';

/** The sender of the same example, as the VAPID key pair of the instance. */
const INSTANCE_PUBLIC_KEY = 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8';
const INSTANCE_PRIVATE_KEY = 'yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw';

function configureWebPush(): void
{
    config(['app.url' => 'https://brain.example']);
    app(SettingsContract::class)->set([VapidKeyService::SETTING_KEY => json_encode(['publicKey' => INSTANCE_PUBLIC_KEY, 'privateKey' => INSTANCE_PRIVATE_KEY], JSON_THROW_ON_ERROR)]);
}

/** @return array{endpoint: string, p256dh: string, auth: string, label: string} */
function phonePayload(string $endpoint = PHONE_ENDPOINT, string $label = 'iPhone'): array
{
    return ['endpoint' => $endpoint, 'p256dh' => PHONE_PUBLIC_KEY, 'auth' => PHONE_AUTH, 'label' => $label];
}

function registeredPhone(User $user, string $endpoint = PHONE_ENDPOINT, string $label = 'iPhone'): WebPushSubscription
{
    $phone = (new WebPushSubscription)->forceFill([
        ...phonePayload($endpoint, $label), 'user_id' => $user->id, 'endpoint_hash' => WebPushService::endpointHash($endpoint),
    ]);
    $phone->save();

    return $phone;
}

/** Answers for the push services behind the real outbound guard. */
function fakePushServices(int $status = 201, string $address = '93.184.215.14', array $headers = []): Factory
{
    $factory = FakeOutboundHttpFactory::fake(static fn () => Factory::response('', $status, $headers));
    $stack = OutboundHttpStackData::make(new FakeHostResolver(['fcm.googleapis.com' => [$address], 'web.push.apple.com' => [$address]]), httpFactory: $factory);
    app()->instance(PushServiceClientService::class, new PushServiceClientService($stack->client));

    return $factory;
}

/** Reads a message as the phone does (RFC 8291 and RFC 8188). @return array<string, mixed> */
function readPushMessage(Request $request): array
{
    $decode = static fn (string $value): string => base64_decode(strtr($value, '-_', '+/'), true) ?: '';
    $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $body = $request->body();
    [$salt, $sender, $cipher] = [substr($body, 0, 16), substr($body, 21, 65), substr($body, 86)];
    $key = static fn (string $point, array $private = []): JWK => new JWK([
        'kty' => 'EC', 'crv' => 'P-256', 'x' => $encode(substr($point, 1, 32)), 'y' => $encode(substr($point, 33, 32)), ...$private,
    ]);
    $phone = $decode(PHONE_PUBLIC_KEY);
    $shared = openssl_pkey_derive(ECKey::convertToPEM($key($sender)), ECKey::convertToPEM($key($phone, ['d' => PHONE_PRIVATE_KEY])), 32);
    $ikm = hash_hkdf('sha256', (string) $shared, 32, "WebPush: info\0".$phone.$sender, $decode(PHONE_AUTH));
    $plain = openssl_decrypt(
        substr($cipher, 0, -16), 'aes-128-gcm', hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt), OPENSSL_RAW_DATA,
        hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt), substr($cipher, -16),
    );

    return json_decode(rtrim((string) $plain, "\0\2"), true, flags: JSON_THROW_ON_ERROR);
}
