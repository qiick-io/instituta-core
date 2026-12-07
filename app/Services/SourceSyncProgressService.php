<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Source;
use Illuminate\Support\Facades\Cache;

/** Publishes short-lived first-sync progress without changing source or snapshot state. */
final class SourceSyncProgressService
{
    public function record(Source $source, ?int $indexed = null, ?int $total = null): void
    {
        if ($source->last_synced_at === null) {
            rescue(fn () => Cache::put($this->key($source), ['indexed' => $indexed, 'total' => $total], now()->addHour()), report: false);
        }
    }

    /** @return array{indexed: int|null, total: int|null} */
    public function read(Source $source): array
    {
        $progress = rescue(fn () => Cache::get($this->key($source)), report: false);

        return [
            'indexed' => is_int($progress['indexed'] ?? null) ? $progress['indexed'] : null,
            'total' => is_int($progress['total'] ?? null) ? $progress['total'] : null,
        ];
    }

    private function key(Source $source): string
    {
        return 'instituta.first-sync-progress:'.$source->id;
    }
}
