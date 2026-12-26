<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

/**
 * `passport:purge --expired` in small batches that commit on their own. Passport runs one DELETE per
 * table on an unindexed column, which can block new tokens on MySQL while a backlog goes.
 *
 * laravel-mcp-oauth detects a rotated refresh token that is used again only while its row and its
 * access token exist. So an access token stays as long as a refresh token of it, a revoked one
 * included. Each row carries its own expiry, so a changed token lifetime needs no other window.
 */
final class InstitutaPruneOAuthTokensCommand extends Command
{
    private const int RETENTION_DAYS = 30;

    private const int BATCH_SIZE = 500;

    protected $signature = 'instituta:prune-oauth-tokens {--dry-run : Count rows without deleting them}';

    protected $description = 'Prune OAuth tokens and authorization codes that expired at least 30 days ago';

    public function handle(): int
    {
        $cutoff = CarbonImmutable::now()->subDays(self::RETENTION_DAYS);

        // Refresh tokens first: an interrupted run then never leaves one without its access token.
        $expiredRows = [
            'refresh tokens' => Passport::refreshToken()->newQuery()->where('expires_at', '<', $cutoff),
            'access tokens' => Passport::token()->newQuery()->where('expires_at', '<', $cutoff)
                ->whereDoesntHave('refreshToken', fn (Builder $refreshTokens): Builder => $refreshTokens
                    ->where(fn (Builder $kept): Builder => $kept->whereNull('expires_at')->orWhere('expires_at', '>=', $cutoff))),
            'authorization codes' => Passport::authCode()->newQuery()->where('expires_at', '<', $cutoff),
        ];
        $isDryRun = (bool) $this->option('dry-run');
        $counts = [];

        foreach ($expiredRows as $label => $rows) {
            $counts[] = ($isDryRun ? $rows->count() : $this->deleteInBatches($rows)).' '.$label;
        }

        $this->info(($isDryRun ? 'Would prune ' : 'Pruned ').implode(', ', $counts).'.');

        return self::SUCCESS;
    }

    /**
     * Reads each batch of ids without locks, in primary key order, because expires_at has no index.
     * Then deletes them one id at a time in one short transaction. MySQL can answer a DELETE with a
     * long id list with a full scan, which locks the whole table against new tokens.
     *
     * @param  Builder<covariant Model>  $rows
     */
    private function deleteInBatches(Builder $rows): int
    {
        $deletedCount = 0;

        $rows->select('id')->useWritePdo()->chunkById(self::BATCH_SIZE, function (Collection $batch) use (&$deletedCount): void {
            DB::transaction(function () use ($batch, &$deletedCount): void {
                foreach ($batch as $row) {
                    $deletedCount += $row->newQueryWithoutScopes()->whereKey($row->getKey())->delete();
                }
            });
        });

        return $deletedCount;
    }
}
