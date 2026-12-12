<?php

declare(strict_types=1);

namespace App\Data;

/**
 * An Idempotency-Key a create request carried (#379), stored on the row it creates.
 */
final readonly class IdempotencyKeyData
{
    /**
     * @param  string  $key  The key as a lower-case UUID.
     * @param  string  $fingerprint  SHA-256 of the method, path and exact body bytes.
     */
    public function __construct(
        public string $key,
        public string $fingerprint,
    ) {}
}
