<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Models\Item;
use App\Services\Authorization\BrainPerimeterQueryService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A constant-cost marker that tells the browser whether a graph it kept in memory is still
 * what this reader would load. Database triggers bump two counters per organisation in the
 * writing transaction; the marker hashes them with the reader's live perimeter and the next
 * time a grant or group membership starts or ends, so a timed revocation also changes it.
 */
final class GraphRevisionService
{
    /** Above this many readable items the browser loads the overview fresh instead of reusing. */
    public const int REUSE_ITEM_LIMIT = 20_000;

    public const string GRAPH_COUNTER = 'graph_revision';

    public const string ACCESS_COUNTER = 'access_revision';

    public const array COUNTERS = [self::GRAPH_COUNTER, self::ACCESS_COUNTER];

    /**
     * Every table whose writes can change what the graph shows or who may read it, with the
     * counter it bumps and the SQL for its organisation. `{row}` is NEW or OLD; `nullable:`
     * marks an organisation that can be absent, which bumps every organisation.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const array TRIGGERED_TABLES = [
        'items' => [self::GRAPH_COUNTER, '{row}.organisation_id'],
        'item_links' => [self::GRAPH_COUNTER, '{row}.organisation_id'],
        'sources' => [self::GRAPH_COUNTER, '{row}.organisation_id'],
        'proposals' => [self::GRAPH_COUNTER, '{row}.organisation_id'],
        'gap_reports' => [self::GRAPH_COUNTER, '{row}.organisation_id'],
        'resource_grants' => [self::ACCESS_COUNTER, 'nullable:{row}.organisation_id'],
        'principals' => [self::ACCESS_COUNTER, 'nullable:{row}.organisation_id'],
        'user_groups' => [self::ACCESS_COUNTER, 'nullable:{row}.organisation_id'],
        'user_group_user' => [self::ACCESS_COUNTER, 'nullable:(SELECT user_groups.organisation_id FROM user_groups WHERE user_groups.id = {row}.user_group_id)'],
        'user_group_role' => [self::ACCESS_COUNTER, 'nullable:(SELECT user_groups.organisation_id FROM user_groups WHERE user_groups.id = {row}.user_group_id)'],
        'model_has_roles' => [self::ACCESS_COUNTER, 'nullable:{row}.organisation_id'],
        'companies' => [self::ACCESS_COUNTER, '{row}.organisation_id'],
        'products' => [self::ACCESS_COUNTER, '(SELECT companies.organisation_id FROM companies WHERE companies.id = {row}.company_id)'],
    ];

    /** Set once per process: whether the migration could install every trigger. */
    private static ?bool $hasTriggers = null;

    public static function triggerName(string $table, ?string $event = null): string
    {
        return 'graph_rev_'.$table.($event === null ? '' : '_'.strtolower($event));
    }

    /**
     * Null disables reuse: no triggers, no organisation, or more readable items than the limit.
     *
     * @param  int|null  $readableCount  Pass a count the caller already has to skip the capped count.
     */
    public function revision(PerimeterData $perimeter, ?int $readableCount = null): ?string
    {
        if (! $this->hasTriggers()) {
            return null;
        }

        $counters = DB::table('principals')->useWritePdo()
            ->join('organisations', 'organisations.id', '=', 'principals.organisation_id')
            ->where('principals.id', $perimeter->principalId)
            ->first(['organisations.id', 'organisations.'.self::GRAPH_COUNTER, 'organisations.'.self::ACCESS_COUNTER]);
        if ($counters === null) {
            return null;
        }

        $readableCount ??= DB::query()->fromSub(
            app(BrainPerimeterQueryService::class)->restrict(Item::query(), $perimeter, shouldUseRecordLookup: true)
                ->select('items.id')->limit(self::REUSE_ITEM_LIMIT + 1),
            'capped',
        )->count();
        if ($readableCount > self::REUSE_ITEM_LIMIT) {
            return null;
        }

        return hash('xxh128', (string) json_encode([
            (array) $counters,
            $perimeter->toArray(),
            $this->nextAccessBoundary((string) $counters->id),
        ]));
    }

    /** The next start or end of a grant or group membership: passing it changes the marker. */
    private function nextAccessBoundary(string $organisationId): mixed
    {
        $now = now('UTC')->toDateTimeString();
        $inOrganisation = static fn (Builder $query, string $column): Builder => $query
            ->where(fn (Builder $scope) => $scope->whereNull($column)->orWhere($column, $organisationId));
        $grants = static fn (string $column): Builder => $inOrganisation(
            DB::table('resource_grants')->select("{$column} as boundary")->where($column, '>', $now),
            'organisation_id',
        );
        $memberships = static fn (string $column): Builder => $inOrganisation(
            DB::table('user_group_user')->join('user_groups', 'user_groups.id', '=', 'user_group_user.user_group_id')
                ->select("user_group_user.{$column} as boundary")->where("user_group_user.{$column}", '>', $now),
            'user_groups.organisation_id',
        );

        return DB::query()->useWritePdo()->fromSub(
            $grants('starts_at')->unionAll($grants('expires_at'))
                ->unionAll($memberships('starts_at'))->unionAll($memberships('expires_at')),
            'boundaries',
        )->min('boundary');
    }

    private function hasTriggers(): bool
    {
        return self::$hasTriggers ??= $this->countInstalledTriggers() === $this->expectedTriggerCount();
    }

    private function expectedTriggerCount(): int
    {
        return count(self::TRIGGERED_TABLES) * (DB::getDriverName() === 'pgsql' ? 1 : 3);
    }

    private function countInstalledTriggers(): int
    {
        $names = [];
        foreach (array_keys(self::TRIGGERED_TABLES) as $table) {
            $names = [...$names, ...(DB::getDriverName() === 'pgsql'
                ? [self::triggerName($table)]
                : array_map(static fn (string $event): string => self::triggerName($table, $event), ['INSERT', 'UPDATE', 'DELETE']))];
        }

        return match (DB::getDriverName()) {
            'sqlite' => DB::table('sqlite_master')->where('type', 'trigger')->whereIn('name', $names)->count(),
            'pgsql' => DB::table('pg_trigger')->whereIn('tgname', $names)->count(),
            default => DB::table('information_schema.triggers')->where('trigger_schema', DB::getDatabaseName())
                ->whereIn('trigger_name', $names)->count(),
        };
    }
}
