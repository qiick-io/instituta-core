<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\AgentSession;
use App\Models\Organisation;
use App\Models\VaultVersion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Expires agent handles and removes unused snapshot memberships while retaining change-feed labels. */
final class PruneVaultHistoryAction
{
    /** @return array{sessions: int, snapshots: int} */
    public function execute(bool $isDryRun): array
    {
        $sessions = AgentSession::query()->where(fn (Builder $expired) => $expired->where('started_at', '<', AgentSession::retentionCutoff())->orWhereNotNull('invalidated_at'));
        $snapshots = $this->eligibleSnapshots();

        if ($isDryRun) {
            return ['sessions' => $sessions->count(), 'snapshots' => $snapshots->count()];
        }

        $deletedSessions = 0;
        $prunedSnapshots = 0;

        $sessions->chunkById(500, function ($expired) use (&$deletedSessions): void {
            $deletedSessions += AgentSession::query()->whereKey($expired->modelKeys())->delete();
        });

        $snapshots->select(['id', 'organisation_id'])->chunkById(100, function ($batch) use (&$prunedSnapshots): void {
            foreach ($batch as $candidate) {
                $prunedSnapshots += (int) $this->pruneSnapshot($candidate);
            }
        });

        return ['sessions' => $deletedSessions, 'snapshots' => $prunedSnapshots];
    }

    /** @return Builder<VaultVersion> */
    private function eligibleSnapshots(): Builder
    {
        $cutoff = now()->subDays(max(1, (int) config('instituta.snapshot_retention.snapshot_days', 90)));

        return VaultVersion::query()->whereNotNull('sequence')->whereNull('pruned_at')->where('created_at', '<', $cutoff)
            ->whereExists(fn ($later) => $later->from('vault_versions as later')->selectRaw('1')
                ->whereColumn('later.organisation_id', 'vault_versions.organisation_id')->whereColumn('later.sequence', '>', 'vault_versions.sequence'))
            ->whereDoesntHave('contextFreezes', fn (Builder $freezes) => $freezes->active())
            ->whereDoesntHave('agentSessions', fn (Builder $sessions) => $sessions->active()->where('started_at', '>=', AgentSession::retentionCutoff()));
    }

    private function pruneSnapshot(VaultVersion $candidate): bool
    {
        return DB::transaction(function () use ($candidate): bool {
            // Context holds this lock while pinning a snapshot. Freeze creation locks the vault.
            Organisation::query()->lockForUpdate()->find($candidate->organisation_id);
            $vault = VaultVersion::query()->lockForUpdate()->find($candidate->id);

            if ($vault === null || ! $this->eligibleSnapshots()->whereKey($vault->id)->exists()) {
                return false;
            }

            $memberships = DB::table('vault_version_items')->where('vault_version_id', $vault->id);

            while (($items = (clone $memberships)->orderBy('item_id')->limit(500)->pluck('item_id'))->isNotEmpty()) {
                (clone $memberships)->whereIn('item_id', $items)->delete();
            }

            $vault->forceFill(['pruned_at' => now()])->save();

            return true;
        }, attempts: 3);
    }
}
