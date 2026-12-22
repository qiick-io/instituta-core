<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\OffboardingRequest;
use App\Services\ClientExportStorageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

#[AsCommand(name: 'instituta:prune-client-exports')]
final class PruneClientExportsCommand extends Command
{
    private const int RETENTION_DAYS = 7;

    protected $signature = 'instituta:prune-client-exports';

    protected $description = 'Delete expired client exports from app-managed storage';

    public function handle(ClientExportStorageService $files): int
    {
        $cutoff = now()->subDays(self::RETENTION_DAYS);
        $expired = OffboardingRequest::query()
            ->whereNotNull('export_path')
            ->where('requested_at', '<=', $cutoff)
            ->where(fn ($query) => $query->whereNull('erased_at')->orWhere('erased_at', '<=', $cutoff));

        $hasFailures = false;
        foreach ($expired->lazyById() as $candidate) {
            try {
                DB::transaction(function () use ($expired, $candidate, $files): void {
                    $request = (clone $expired)->lockForUpdate()->find($candidate->id);
                    if ($request?->export_path !== null && $files->deleteManaged($request->export_path)) {
                        $request->forceFill(['export_path' => null, 'export_index_hash' => null])->save();
                    }
                });
            } catch (Throwable $failure) {
                $hasFailures = true;
                Log::warning('An expired client export could not be pruned.', [
                    'offboarding_request_id' => $candidate->id,
                    'exception_type' => $failure::class,
                ]);
            }
        }

        return $hasFailures ? self::FAILURE : self::SUCCESS;
    }
}
