<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Reads pending and failed queue rows for the System → Jobs settings page.
 */
final class JobsMonitorService
{
    /**
     * @return array{pending_count: int, failed: list<array{uuid: string, queue: string, display_name: string, exception: string, failed_at: string}>}
     */
    public function snapshot(): array
    {
        $pendingCount = 0;
        $failed = [];

        try {
            if (Schema::hasTable('jobs')) {
                $pendingCount = (int) DB::table('jobs')->count();
            }

            if (Schema::hasTable('failed_jobs')) {
                $failed = DB::table('failed_jobs')
                    ->orderByDesc('failed_at')
                    ->limit(50)
                    ->get(['uuid', 'queue', 'payload', 'exception', 'failed_at'])
                    ->map(static function (object $row): array {
                        $exception = (string) $row->exception;
                        $firstLine = strtok($exception, "\n") ?: $exception;

                        return [
                            'uuid' => (string) $row->uuid,
                            'queue' => (string) $row->queue,
                            'display_name' => self::displayNameFromPayload((string) $row->payload),
                            'exception' => mb_substr($firstLine, 0, 240),
                            'failed_at' => (string) $row->failed_at,
                        ];
                    })
                    ->values()
                    ->all();
            }
        } catch (Throwable) {
            return [
                'pending_count' => 0,
                'failed' => [],
            ];
        }

        return [
            'pending_count' => $pendingCount,
            'failed' => array_values($failed),
        ];
    }

    private static function displayNameFromPayload(string $payload): string
    {
        $decoded = json_decode($payload, true);

        if (! is_array($decoded)) {
            return 'Job';
        }

        $displayName = $decoded['displayName'] ?? null;

        if (is_string($displayName) && $displayName !== '') {
            return $displayName;
        }

        $commandName = data_get($decoded, 'data.commandName');

        return is_string($commandName) && $commandName !== '' ? $commandName : 'Job';
    }
}
