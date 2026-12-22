<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Creates and drops brain perimeter SQL views (union + per-type candidates).
 *
 * Shared by the create migration and the additive upgrade migration so a beta
 * database that already ran the create before candidates were folded in can
 * recreate them through `php artisan migrate` / `instituta:upgrade`.
 */
final class BrainPerimeterViewsService
{
    private const array MOVABLE_RECORD_TABLES = ['items', 'item_aliases', 'item_changes', 'item_revisions'];

    /**
     * Drop existing projections and recreate candidates, the union and product scope.
     *
     * Idempotent: safe on a fresh database and on one that only has the old union.
     */
    public function create(bool $withSourceMoves = false): void
    {
        $this->drop();

        $driver = DB::connection()->getDriverName();
        $isMysqlFamily = in_array($driver, ['mysql', 'mariadb'], true);
        $keyFor = static fn (string $table, string $column = 'id'): string => $isMysqlFamily
            ? "concat('{$table}:', {$column})"
            : "'{$table}:' || CAST({$column} AS text)";
        // Standalone candidate views cannot inherit utf8mb4 from a UNION peer the way
        // brain_perimeter_records does; bare NULL becomes charset binary on MySQL and
        // then COLLATE utf8mb4_0900_bin in the evaluator fails (SQLSTATE 1253). Match the
        // Laravel utf8mb4_unicode_ci columns so UNION ALL does not mix 0900_ai_ci.
        $nullText = $isMysqlFamily
            ? 'CAST(NULL AS CHAR(255) CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci'
            : ($driver === 'pgsql' ? 'CAST(NULL AS text)' : 'NULL');
        $nullUuid = $isMysqlFamily
            ? 'CAST(NULL AS CHAR(36) CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci'
            : ($driver === 'pgsql' ? 'CAST(NULL AS uuid)' : 'NULL');
        $emptyPath = $isMysqlFamily
            ? "CAST('' AS CHAR(255) CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci"
            : "''";

        $items = $driver === 'mysql' ? 'perimeter_record_key' : $keyFor('items');
        $aliases = $keyFor('item_aliases');
        $changes = $keyFor('item_changes');
        $revisions = $driver === 'mysql' ? 'perimeter_record_key' : $keyFor('item_revisions');
        $proposals = $keyFor('proposals', 'proposals.id');
        $sources = $keyFor('sources');
        $gaps = $keyFor('gap_reports');
        $organisations = $keyFor('organisations');
        $companies = $keyFor('companies');
        $products = $keyFor('products', 'products.id');
        $apiKeys = $keyFor('api_keys', 'api_keys.id');
        $organisationScope = $keyFor('scope-organisations');
        $companyScope = $keyFor('scope-companies');
        $productScope = $keyFor('scope-products', 'products.id');

        // Prefix record keys so two resource tables can safely use the same UUID.
        // Separate scope rows let reads check restricted visibility without matching an area or path grant.
        $branches = [
            'items' => <<<SQL
                SELECT {$items} AS record_key, id AS record_id, 'items' AS record_type, organisation_id, company_id, product_id,
                    path, area, visibility FROM items
                SQL,
            'item_aliases' => <<<SQL
                SELECT {$aliases} AS record_key, id AS record_id, 'item_aliases' AS record_type, organisation_id, company_id, product_id,
                    path, area, visibility FROM item_aliases
                SQL,
            'item_changes' => <<<SQL
                SELECT {$changes} AS record_key, id AS record_id, 'item_changes' AS record_type, organisation_id, company_id, product_id,
                    path, area, visibility FROM item_changes
                SQL,
            'item_revisions' => <<<SQL
                SELECT {$revisions} AS record_key, id AS record_id, 'item_revisions' AS record_type, organisation_id, company_id, product_id,
                    path, area, visibility FROM item_revisions
                SQL,
            'proposals' => <<<SQL
                SELECT {$proposals} AS record_key, proposals.id AS record_id, 'proposals' AS record_type, proposals.organisation_id, proposals.company_id, proposals.product_id,
                    proposals.path, COALESCE(proposals.area, base_item.area) AS area,
                    COALESCE(base_item.visibility, native_source.default_visibility, 'internal') AS visibility
                FROM proposals LEFT JOIN items base_item
                    ON base_item.organisation_id = proposals.organisation_id AND base_item.source_id = proposals.source_id
                    AND base_item.path = proposals.path
                LEFT JOIN sources native_source ON native_source.id = proposals.source_id
                    AND native_source.organisation_id = proposals.organisation_id AND native_source.provider = 'native'
                SQL,
            'sources' => <<<SQL
                SELECT {$sources} AS record_key, id AS record_id, 'sources' AS record_type, organisation_id, company_id, product_id,
                    path, {$nullText} AS area, default_visibility AS visibility FROM sources
                SQL,
            'gap_reports' => <<<SQL
                SELECT {$gaps} AS record_key, id AS record_id, 'gap_reports' AS record_type, organisation_id, company_id, product_id,
                    {$nullText} AS path, {$nullText} AS area, 'internal' AS visibility FROM gap_reports
                SQL,
            'organisations' => <<<SQL
                SELECT {$organisations} AS record_key, id AS record_id, 'organisations' AS record_type, id AS organisation_id, {$nullUuid} AS company_id, {$nullUuid} AS product_id,
                    {$nullText} AS path, {$nullText} AS area, 'public' AS visibility FROM organisations
                SQL,
            'companies' => <<<SQL
                SELECT {$companies} AS record_key, id AS record_id, 'companies' AS record_type, organisation_id, id AS company_id, {$nullUuid} AS product_id,
                    {$nullText} AS path, {$nullText} AS area, 'public' AS visibility FROM companies
                SQL,
            'products' => <<<SQL
                SELECT {$products} AS record_key, products.id AS record_id, 'products' AS record_type, companies.organisation_id, companies.id AS company_id, products.id AS product_id,
                    {$nullText} AS path, {$nullText} AS area, 'public' AS visibility
                FROM products INNER JOIN companies ON companies.id = products.company_id
                SQL,
            'api_keys' => <<<SQL
                SELECT {$apiKeys} AS record_key, api_keys.id AS record_id, 'api_keys' AS record_type, principals.organisation_id,
                    COALESCE(key_products.company_id, key_companies.id) AS company_id, key_products.id AS product_id, {$nullText} AS path, {$nullText} AS area, 'public' AS visibility
                FROM api_keys INNER JOIN principals ON principals.id = api_keys.owner_principal_id
                LEFT JOIN products key_products ON api_keys.scope_type = 'product' AND key_products.id = api_keys.scope_id
                LEFT JOIN companies key_companies ON api_keys.scope_type = 'company' AND key_companies.id = api_keys.scope_id
                SQL,
            'scope-organisations' => <<<SQL
                SELECT {$organisationScope} AS record_key, id AS record_id, 'scope-organisations' AS record_type, id AS organisation_id, {$nullUuid} AS company_id, {$nullUuid} AS product_id,
                    {$emptyPath} AS path, {$nullText} AS area, 'restricted' AS visibility FROM organisations
                SQL,
            'scope-companies' => <<<SQL
                SELECT {$companyScope} AS record_key, id AS record_id, 'scope-companies' AS record_type, organisation_id, id AS company_id, {$nullUuid} AS product_id,
                    {$emptyPath} AS path, {$nullText} AS area, 'restricted' AS visibility FROM companies
                SQL,
            'scope-products' => <<<SQL
                SELECT {$productScope} AS record_key, products.id AS record_id, 'scope-products' AS record_type, companies.organisation_id, companies.id AS company_id, products.id AS product_id,
                    {$emptyPath} AS path, {$nullText} AS area, 'restricted' AS visibility
                FROM products INNER JOIN companies ON companies.id = products.company_id
                SQL,
        ];

        if ($withSourceMoves) {
            foreach (self::MOVABLE_RECORD_TABLES as $table) {
                $key = $driver === 'mysql' && in_array($table, ['items', 'item_revisions'], true)
                    ? $table.'.perimeter_record_key'
                    : $keyFor($table, $table.'.id');
                $scope = $this->moveScopeColumn($table, 'company_id').', '.$this->moveScopeColumn($table, 'product_id');
                $sourceScope = $this->moveScopeJoin($table)." WHERE (moving_source.id IS NULL
                    OR moving_source.ingest_state <> 'paused' OR moving_source.content_state <> 'hidden')";
                $branches[$table] = "SELECT {$key} AS record_key, {$table}.id AS record_id, '{$table}' AS record_type,
                    {$table}.organisation_id, {$scope}, {$table}.path, {$table}.area, {$table}.visibility
                    FROM {$table} ".$sourceScope;

                $base = $table === 'item_changes' ? 'published_item_changes' : $table;
                $fields = array_map(fn (string $column): string => in_array($column, ['company_id', 'product_id'], true)
                    ? $this->moveScopeColumn($table, $column)
                    : $table.'.'.DB::connection()->getQueryGrammar()->wrap($column), Schema::getColumnListing($table));
                DB::statement('CREATE VIEW '.self::sourceScopedView($table).' AS SELECT '.implode(', ', $fields)
                    ." FROM {$base} AS {$table} ".$sourceScope);
            }
        }

        foreach ($branches as $recordType => $select) {
            DB::statement('CREATE VIEW '.$this->candidateView($recordType)." AS {$select}");
        }

        // Inline the same SELECTs so the union stays one view deep (SQLite parser limit).
        DB::statement('CREATE VIEW brain_perimeter_records AS '.implode("\nUNION ALL\n", array_values($branches)));

        DB::statement('CREATE VIEW brain_perimeter_product_scope AS '.$this->productScopeSql('brain_perimeter_records'));
    }

    /**
     * Product membership is shared by the persistent view and statement-local candidate sets.
     * The relation name is a code-owned SQL identifier with the brain candidate columns.
     */
    public function productScopeSql(string $recordRelation, bool $shouldUseRecordLookup = false): string
    {
        $memberships = <<<SQL
            SELECT records.record_key, companies.organisation_id, products.id AS product_id
            FROM products INNER JOIN companies ON companies.id = products.company_id
            INNER JOIN {$recordRelation} records ON records.organisation_id = companies.organisation_id
            SQL;
        $direct = 'records.product_id = products.id';
        $inherited = <<<'SQL'
            records.product_id IS NULL AND (records.company_id = companies.id OR records.company_id IS NULL)
            AND products.inherits_from_parent = TRUE AND records.record_type IN ('items', 'item_aliases', 'item_changes', 'item_revisions', 'proposals')
            SQL;

        if ($shouldUseRecordLookup) {
            // A mergeable relation lets MySQL look up the record before expanding memberships.
            return "{$memberships} AND ({$direct} OR ({$inherited}))";
        }

        // Every record can pair with several products. Hash the few products instead of the records,
        // which overflow MySQL's join buffer into 16 MiB of spill-file buffers.
        $inheritedMemberships = str_replace('SELECT records', 'SELECT /*+ JOIN_PREFIX(products, companies) */ records', $memberships);

        return "{$memberships} AND {$direct} UNION ALL {$inheritedMemberships} AND {$inherited}";
    }

    /**
     * The SQLite migration preview cannot see the indexed keys or prove that MySQL views use them.
     *
     * @return list<string>
     */
    public function mysqlRecordKeyProblems(Builder $schema): array
    {
        $definitions = array_column($schema->getViews($schema->getCurrentSchemaName()), 'definition', 'name');
        $problems = [];

        foreach (['items', 'item_revisions'] as $table) {
            if (! $schema->hasColumn($table, 'perimeter_record_key')) {
                $problems[] = "Column [{$table}.perimeter_record_key] is missing.";
            } elseif (! $schema->hasIndex($table, ['perimeter_record_key'], 'unique')) {
                $problems[] = "Unique index on [{$table}.perimeter_record_key] is missing.";
            }

            $projection = "`{$table}`.`perimeter_record_key` as `record_key`";

            foreach ([$this->candidateView($table), 'brain_perimeter_records'] as $view) {
                $definition = $definitions[$view] ?? '';

                if ($definition === '') {
                    $problems[] = "View definition [{$view}] is unavailable. Verify SHOW VIEW permission.";
                } elseif (! str_contains(strtolower($definition), $projection)) {
                    $problems[] = "View [{$view}] must project [{$table}.perimeter_record_key] as [record_key].";
                }
            }
        }

        return array_values(array_unique($problems));
    }

    /** Drop the union, product scope and every registered candidate view. */
    public function drop(): void
    {
        DB::statement('DROP VIEW IF EXISTS brain_perimeter_product_scope');
        DB::statement('DROP VIEW IF EXISTS brain_perimeter_company_scope');
        DB::statement('DROP VIEW IF EXISTS brain_perimeter_organisation_scope');
        DB::statement('DROP VIEW IF EXISTS brain_perimeter_records');

        foreach (BrainResourceRegistryService::RECORD_TYPES as $recordType) {
            DB::statement('DROP VIEW IF EXISTS '.$this->candidateView($recordType));
        }

        foreach (self::MOVABLE_RECORD_TABLES as $table) {
            DB::statement('DROP VIEW IF EXISTS '.self::sourceScopedView($table));
        }
    }

    /** Drop only the typed candidate views, leaving the multi-type union in place. */
    public function dropCandidates(): void
    {
        foreach (BrainResourceRegistryService::RECORD_TYPES as $recordType) {
            DB::statement('DROP VIEW IF EXISTS '.$this->candidateView($recordType));
        }
    }

    public function candidateView(string $recordType): string
    {
        return 'brain_'.str_replace('-', '_', $recordType).'_candidates';
    }

    /** A move's source row retains its accepted origin until all physical rows are rewritten. */
    public static function sourceScopedView(string $table): string
    {
        return 'brain_scoped_'.$table;
    }

    public static function sourceScopedTable(string $table): string
    {
        return in_array($table, self::MOVABLE_RECORD_TABLES, true) ? self::sourceScopedView($table).' as '.$table : $table;
    }

    private function moveScopeJoin(string $table): string
    {
        return "LEFT JOIN sources AS moving_source
            ON moving_source.id = {$table}.source_id AND moving_source.organisation_id = {$table}.organisation_id";
    }

    private function moveScopeColumn(string $table, string $column): string
    {
        return "CASE WHEN moving_source.scope_rewrite_id IS NULL THEN {$table}.{$column} ELSE moving_source.{$column} END AS {$column}";
    }
}
