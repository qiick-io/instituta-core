<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use InvalidArgumentException;

/** Keep issued API keys within the lifetime accepted by MCP. */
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

    /** Default CLI and bootstrap keys, and reject dates outside the same limit as the form. */
    public function expirationForIssue(?DateTimeInterface $requested, CarbonImmutable $issuedAt): CarbonImmutable
    {
        $expiresAt = $requested === null
            ? $this->defaultExpiry($issuedAt)
            : CarbonImmutable::instance($requested);

        if ($expiresAt->lte($issuedAt) || $expiresAt->gt($this->deadline($issuedAt))) {
            throw new InvalidArgumentException('API key expiry must be in the future and within '.$this->maximumDays().' days.');
        }

        return $expiresAt;
    }

    /**
     * @return array{defaultDate: string, maximumDate: string, maximumDays: int}
     */
    public function issuanceOptions(): array
    {
        $issuedAt = now()->toImmutable();
        $maximumDays = $this->maximumDays();

        return [
            'defaultDate' => $this->defaultExpiry($issuedAt)->toDateString(),
            'maximumDate' => $this->deadline($issuedAt)->toDateString(),
            'maximumDays' => $maximumDays,
        ];
    }

    private function defaultExpiry(CarbonImmutable $issuedAt): CarbonImmutable
    {
        return $issuedAt->addDays(min(90, $this->maximumDays()));
    }
}
