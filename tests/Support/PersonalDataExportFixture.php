<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Services\PersonalDataExportService;

/** Reads the small fixture exports through the same stream used by the download and command. */
final class PersonalDataExportFixture
{
    /** @param 'profile'|'cli' $surface */
    public static function json(User $user, string $surface, ?User $requestedBy = null): string
    {
        $stream = app(PersonalDataExportService::class)->export($user, $surface, $requestedBy);

        try {
            return (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }

    /** @param 'profile'|'cli' $surface */
    public static function document(User $user, string $surface, ?User $requestedBy = null): array
    {
        return json_decode(self::json($user, $surface, $requestedBy), true, flags: JSON_THROW_ON_ERROR);
    }
}
