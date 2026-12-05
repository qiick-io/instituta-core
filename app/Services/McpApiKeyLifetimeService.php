<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Keep expiry selection for new agent keys within MCP's lifetime limit. */
final class McpApiKeyLifetimeService
{
    public function maximumDays(): int
    {
        return min(365, max(1, (int) config('instituta.mcp.api_key_max_lifetime_days', 365)));
    }

    public function deadline(CarbonInterface $issuedAt): CarbonImmutable
    {
        return $issuedAt->toImmutable()->addDays($this->maximumDays());
    }

    /**
     * @return array{defaultDate: string, maximumDate: string, maximumDays: int}
     */
    public function issuanceOptions(): array
    {
        $issuedAt = now()->toImmutable();
        $maximumDays = $this->maximumDays();

        return [
            'defaultDate' => $issuedAt->addDays(min(90, $maximumDays))->toDateString(),
            'maximumDate' => $this->deadline($issuedAt)->toDateString(),
            'maximumDays' => $maximumDays,
        ];
    }
}
