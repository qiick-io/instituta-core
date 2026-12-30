<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\McpDatabaseTimeoutException;
use App\Models\ApiKey;
use Carbon\CarbonImmutable;
use PDOException;
use Qiick\ApiKeys\ApiKeyUsageService;

/** Records credential usage independently of authentication and tool transactions. */
final readonly class TouchApiKeyUsageAction
{
    public function __construct(private ApiKeyUsageService $usage) {}

    /** OAuth grant usage leaves the API-key IP field untouched. */
    public function execute(ApiKey $key, ?string $clientIp = null): void
    {
        $now = CarbonImmutable::now();
        $throttleSeconds = $clientIp === null
            ? ApiKeyUsageService::DEFAULT_THROTTLE_SECONDS
            : (int) config('api-keys.usage_throttle_seconds', ApiKeyUsageService::DEFAULT_THROTTLE_SECONDS);

        if (! $this->usage->shouldRecord(
            $now,
            $key->last_used_at?->toDateTimeImmutable(),
            $key->last_used_ip,
            $clientIp,
            $throttleSeconds,
            (bool) config('api-keys.usage_bypass_throttle_on_ip_change', true),
        )) {
            return;
        }

        try {
            // A concurrent request may already have refreshed these values since authentication.
            $matchingKey = ApiKey::query()->whereKey($key->id)
                ->whereNull('revoked_at')
                ->where('last_used_at', $key->last_used_at)
                ->where('last_used_ip', $key->last_used_ip);
            $usage = ['last_used_at' => $now, ...($clientIp === null ? [] : ['last_used_ip' => $clientIp])];
            $connection = $matchingKey->getModel()->getConnection();

            if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
                // Last-used metadata can wait for a later request when another operation holds the credential.
                $connection->transaction(static function () use ($matchingKey, $usage): void {
                    if ((clone $matchingKey)->lock('for update skip locked')->value('id') !== null) {
                        $matchingKey->update($usage);
                    }
                });
            } else {
                $matchingKey->update($usage);
            }
        } catch (PDOException|McpDatabaseTimeoutException $exception) {
            report($exception);
        }
    }
}
