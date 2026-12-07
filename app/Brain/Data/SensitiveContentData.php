<?php

declare(strict_types=1);

namespace App\Brain\Data;

/** Classified detector hits carry rule codes only. Scan errors are treated as secrets. */
final readonly class SensitiveContentData
{
    /**
     * @param  list<string>  $secrets
     * @param  list<string>  $personalData
     */
    public function __construct(public array $secrets, public array $personalData) {}

    public function hasPersonalData(): bool
    {
        return $this->personalData !== [];
    }

    public function including(self $hits): self
    {
        return new self(
            array_values(array_unique([...$this->secrets, ...$hits->secrets])),
            array_values(array_unique([...$this->personalData, ...$hits->personalData])),
        );
    }

    public function skipReason(bool $allowsPersonalData = false): ?string
    {
        $reason = $this->secrets[0] ?? ($allowsPersonalData ? null : ($this->personalData[0] ?? null));

        return $reason === null ? null : 'secret_pii:'.$reason;
    }
}
