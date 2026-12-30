<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Services\SettingsRepositoryService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Is the assistant usable right now (#203)? Only when the environment configures a provider
 * (`AI_ASSISTANT_PROVIDER` with its URL or key) and an administrator turned it on in
 * Settings → AI → Models. Neither one alone is enough. A cloud provider
 * counts as online when its key is set; the local OpenAI-compatible endpoint is probed
 * (`GET /models`, 2 s), cached briefly as externa-core does so a busy model does not stick offline.
 */
final readonly class AiProviderStatusService
{
    private const string LOCAL_PROVIDER = 'openai-compatible';

    public function __construct(private SettingsRepositoryService $settings) {}

    /**
     * @return array{enabled: bool, configured: bool, provider: string, online: bool, model: string|null, context_window: int|null}
     */
    public function status(): array
    {
        $provider = $this->configuredProvider();
        $window = $provider === null ? null : config('ai.providers.'.$provider.'.context_window');
        $base = [
            'enabled' => $this->settings->isAiAssistantEnabled(),
            'configured' => $provider !== null,
            'provider' => $provider ?? '',
            'context_window' => is_numeric($window) && (int) $window > 0 ? (int) $window : null,
        ];

        if (! $base['enabled'] || $provider === null) {
            return [...$base, 'online' => false, 'model' => null];
        }

        if ($provider !== self::LOCAL_PROVIDER) {
            return [...$base, 'online' => true, 'model' => null];
        }

        /** @var array{online: bool, model: string|null}|null $cached */
        $cached = Cache::get('ai.assistant.status');
        if (is_array($cached) && $cached['online'] === true) {
            return [...$base, ...$cached];
        }

        $probe = $this->probeLocal();
        Cache::put('ai.assistant.status', $probe, $probe['online'] ? 15 : 3);

        return [...$base, ...$probe];
    }

    /** The switch is on and the environment configures a provider: the gate of every assistant call. */
    public function isAvailable(): bool
    {
        return $this->settings->isAiAssistantEnabled() && $this->configuredProvider() !== null;
    }

    /**
     * `AI_ASSISTANT_PROVIDER` when it names a provider of `config/ai.php` with its endpoint (the local
     * OpenAI-compatible one) or its key (every other one), else null.
     *
     * shortcut: a provider that authenticates without a key (Bedrock with ambient AWS credentials)
     * counts as not configured; add an explicit credential check if an install needs one.
     */
    public function configuredProvider(): ?string
    {
        $provider = config('ai.assistant.provider');
        if (! is_string($provider) || $provider === '' || ! is_array(config('ai.providers.'.$provider))) {
            return null;
        }

        // The local endpoint has a loopback default in config/ai.php; only an explicit URL counts.
        $credential = $provider === self::LOCAL_PROVIDER ? config('ai.assistant.local_url') : config('ai.providers.'.$provider.'.key');

        return is_string($credential) && trim($credential) !== '' ? $provider : null;
    }

    /**
     * @return array{online: bool, model: string|null}
     */
    private function probeLocal(): array
    {
        $baseUrl = rtrim((string) config('ai.providers.'.self::LOCAL_PROVIDER.'.url', 'http://127.0.0.1:11434/v1'), '/');
        $apiKey = (string) config('ai.providers.'.self::LOCAL_PROVIDER.'.key', '');
        $configuredModel = config('ai.providers.'.self::LOCAL_PROVIDER.'.models.text.default');
        $model = is_string($configuredModel) && $configuredModel !== '' ? $configuredModel : null;

        try {
            $request = Http::timeout(2)->acceptJson();
            if ($apiKey !== '') {
                $request = $request->withToken($apiKey);
            }

            $response = $request->get($baseUrl.'/models');

            return ['online' => $response->successful(), 'model' => $model];
        } catch (ConnectionException) {
            return ['online' => false, 'model' => $model];
        } catch (Throwable) {
            return ['online' => false, 'model' => $model];
        }
    }
}
