<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * System → Jobs: pending and failed queue rows for the instance operators.
 */
final class JobsSettingsController extends Controller
{
    public function index(): Response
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
                        $displayName = self::displayNameFromPayload((string) $row->payload);
                        $exception = (string) $row->exception;
                        $firstLine = strtok($exception, "\n") ?: $exception;

                        return [
                            'uuid' => (string) $row->uuid,
                            'queue' => (string) $row->queue,
                            'display_name' => $displayName,
                            'exception' => mb_substr($firstLine, 0, 240),
                            'failed_at' => (string) $row->failed_at,
                        ];
                    })
                    ->all();
            }
        } catch (Throwable) {
            $pendingCount = 0;
            $failed = [];
        }

        return Inertia::render('settings/system/jobs', [
            'pending_count' => $pendingCount,
            'failed' => $failed,
            'queueConnection' => (string) config('queue.default'),
        ]);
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
