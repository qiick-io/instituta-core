<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Exceptions\DenylistHitException;
use App\Brain\Scanners\DenylistScanner;

/**
 * App-layer never-ingest guard over the instance `ingest_denylist` setting (Settings →
 * Authentication & security).
 */
final class DenylistGuardService
{
    public function __construct(
        private readonly DenylistScanner $scanner = new DenylistScanner,
    ) {}

    /**
     * Pure parse of a denylist typed one per line or comma-separated (trim, lowercase, drop
     * empties and duplicates).
     *
     * @return list<string>
     */
    public static function parseTokens(string $raw): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn (string $token): string => mb_strtolower(trim($token)),
            preg_split('/[,\r\n]+/', $raw) ?: [],
        ), static fn (string $token): bool => $token !== '')));
    }

    /**
     * @return list<string>
     */
    public function tokens(): array
    {
        return app(SettingsRepositoryService::class)->ingestDenylist();
    }

    /** Enough rounds for any double or triple percent-encoding a Git host might resolve. */
    private const int MAX_DECODE_ROUNDS = 3;

    /**
     * Refuse when name, remote URL or local path hits the denylist (case-insensitive). Locations are
     * also checked percent-decoded, because a host can resolve an encoded path to a denied repository.
     *
     * @throws DenylistHitException
     */
    public function assertAllowed(?string $name = null, ?string $remoteUrl = null, ?string $localPath = null): void
    {
        $haystacks = array_values(array_filter(
            [$name ?? '', ...$this->spellings($remoteUrl), ...$this->spellings($localPath)],
            static fn (string $value): bool => $value !== '',
        ));

        $this->assertTextAllowed($haystacks);
    }

    /** @param list<string> $fields */
    public function assertTextAllowed(#[\SensitiveParameter] array $fields): void
    {
        $this->scanner->assertAllowed($this->tokens(), $fields);
    }

    /** @return list<string> */
    private function spellings(?string $location): array
    {
        $spellings = [$location ?? ''];

        for ($round = 0; $round < self::MAX_DECODE_ROUNDS; $round++) {
            $decoded = rawurldecode(end($spellings));

            if ($decoded === end($spellings)) {
                break;
            }

            $spellings[] = $decoded;
        }

        return $spellings;
    }
}
