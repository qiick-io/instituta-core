<?php

declare(strict_types=1);

namespace App\Services\WebPush;

use App\Enums\WebPushResultEnum;
use App\Models\User;
use App\Models\WebPushSubscription;
use App\Services\SettingsRepositoryService;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Qiick\Outbound\Http\OutboundHttpException;
use Throwable;

/** Encrypts one message for one phone and hands it to the browser maker's push service. */
final readonly class WebPushService
{
    /** The browser session remembers which phone it is, so signing out can end it. */
    public const string SESSION_KEY = 'web_push.subscription';

    public function __construct(private SettingsRepositoryService $settings, private PushServiceClientService $client) {}

    /** Whether the operator set the VAPID key pair. */
    public function isConfigured(): bool
    {
        return filled(config('instituta.web_push.public_key')) && filled(config('instituta.web_push.private_key'));
    }

    public function isAvailable(): bool
    {
        return $this->isConfigured() && $this->settings->isPushEnabled();
    }

    public static function endpointHash(#[\SensitiveParameter] string $endpoint): string
    {
        return hash_hmac('sha256', $endpoint, Crypt::getKey());
    }

    /**
     * The notification settings of a person. Endpoints and keys never leave the server.
     *
     * @return array{publicKey: string|null, isConfigured: bool, phones: list<array{id: string, label: string, isCurrent: bool, createdAt: string|null, lastSuccessAt: string|null}>}
     */
    public function settingsFor(User $user, mixed $currentId): array
    {
        return [
            'publicKey' => $this->isAvailable() ? (string) config('instituta.web_push.public_key') : null,
            'isConfigured' => $this->isConfigured(),
            'phones' => array_values(WebPushSubscription::query()->where('user_id', $user->id)->orderBy('created_at')->orderBy('id')
                ->get(['id', 'label', 'created_at', 'last_success_at'])
                ->map(static fn (WebPushSubscription $phone): array => [
                    'id' => $phone->id,
                    'label' => $phone->label,
                    'isCurrent' => $phone->id === $currentId,
                    'createdAt' => $phone->created_at?->toIso8601String(),
                    'lastSuccessAt' => $phone->last_success_at?->toIso8601String(),
                ])->all()),
        ];
    }

    /**
     * Never throws: an exception of the library could carry the endpoint or a key into the logs.
     *
     * @param  array<string, string>  $message
     */
    public function send(WebPushSubscription $phone, #[\SensitiveParameter] array $message, int $lifetimeSeconds): WebPushResultEnum
    {
        try {
            $factory = new HttpFactory;
            $push = new WebPush(
                ['VAPID' => [
                    'subject' => (string) (config('instituta.web_push.subject') ?: config('app.url')),
                    'publicKey' => (string) config('instituta.web_push.public_key'),
                    'privateKey' => (string) config('instituta.web_push.private_key'),
                ]],
                ['TTL' => $lifetimeSeconds, 'urgency' => 'high'],
                $this->client,
                $factory,
                $factory,
            );
            $status = $push->sendOneNotification(
                new Subscription($phone->endpoint, $phone->p256dh, $phone->auth, ContentEncoding::aes128gcm),
                json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            )->getResponse()?->getStatusCode() ?? 0;
        } catch (OutboundHttpException) {
            return WebPushResultEnum::Retry;
        } catch (Throwable $failure) {
            Log::warning('A push message could not be prepared.', ['subscription_id' => $phone->id, 'exception' => $failure::class]);

            return WebPushResultEnum::Refused;
        }

        $result = match (true) {
            $status >= 200 && $status < 300 => WebPushResultEnum::Sent,
            in_array($status, [404, 410], true) => WebPushResultEnum::Gone,
            $status === 429 || $status >= 500 => WebPushResultEnum::Retry,
            default => WebPushResultEnum::Refused,
        };
        if ($result === WebPushResultEnum::Refused) {
            Log::warning('A push service refused a message.', ['subscription_id' => $phone->id, 'status' => $status]);
        }

        return $result;
    }
}
