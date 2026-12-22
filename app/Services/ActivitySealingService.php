<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Activity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lets laravel-audit take over from a release that wrote activity without it. While a deploy is
 * switching, or after a rollback, that release still adds rows without a chain and edits rows on
 * account erasure, which would break a sealed chain.
 */
final class ActivitySealingService
{
    /** The commands that must see every row in the chain and log it belongs to. */
    public const array COMMANDS = ['audit:seal', ...ActivityRetentionService::PURGE_COMMANDS];

    /** Time to drain the previous release, or to return to it without touching a chain. */
    private const int GRACE_HOURS = 24;

    private const int CHUNK_SIZE = 1000;

    public function __construct(private readonly SettingsRepositoryService $settings) {}

    /** The first scheduler run of this release starts the grace period; sealing is due when it ends. */
    public function isDue(): bool
    {
        $startsAt = $this->settings->all()[SettingsRepositoryService::ACTIVITY_SEALING_STARTS_AT];

        if (! is_string($startsAt)) {
            $this->settings->save([SettingsRepositoryService::ACTIVITY_SEALING_STARTS_AT => now('UTC')->addHours(self::GRACE_HOURS)->toIso8601ZuluString()]);

            return false;
        }

        return CarbonImmutable::parse($startsAt)->isPast();
    }

    /**
     * Puts unsealed rows in the chain of their organisation and names those without a log, because
     * a purge can apply the saved age only to a named log. It runs before every seal and purge, so a
     * late row of the previous release is caught: a row is sealed five minutes after it is written.
     */
    public function adoptLegacyRows(): void
    {
        $table = (new Activity)->getTable();
        $unnamed = static fn (Builder $query) => $query->whereNull('log_name')->orWhereRaw("trim(log_name) = ''");
        $unchained = static fn (Builder $query) => $query->whereNull('chain_key')->whereNotNull('organisation_id');

        do {
            $ids = DB::table($table)->useWritePdo()->whereNull('content_hash')
                ->where(static fn (Builder $query) => $query->where($unnamed)->orWhere($unchained))
                ->orderBy('id')->limit(self::CHUNK_SIZE)->pluck('id')->all();

            DB::table($table)->whereIn('id', $ids)->whereNull('content_hash')->where($unnamed)->update(['log_name' => 'default']);
            DB::table($table)->whereIn('id', $ids)->whereNull('content_hash')->where($unchained)->update(['chain_key' => DB::raw('lower(organisation_id)')]);
        } while (count($ids) === self::CHUNK_SIZE);
    }
}
