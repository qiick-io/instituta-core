<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL's migrate:fresh leaves views unless --drop-views is passed.
        // Recreate our projections after the underlying tables have been rebuilt.
        $this->down();

        $driver = DB::connection()->getDriverName();
        $keyFor = static fn (string $table, string $column = 'id'): string => in_array($driver, ['mysql', 'mariadb'], true)
            ? "concat('{$table}:', {$column})"
            : "'{$table}:' || CAST({$column} AS text)";

        $items = $keyFor('items');
        $aliases = $keyFor('item_aliases');
        $changes = $keyFor('item_changes');
        $revisions = $keyFor('item_revisions');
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
        DB::statement(<<<SQL
            CREATE VIEW brain_perimeter_records AS
            SELECT {$items} AS record_key, id AS record_id, 'items' AS record_type, organisation_id, company_id, product_id,
                path, area, visibility FROM items
            UNION ALL
            SELECT {$aliases}, id, 'item_aliases', organisation_id, company_id, product_id, path, area, visibility FROM item_aliases
            UNION ALL
            SELECT {$changes}, id, 'item_changes', organisation_id, company_id, product_id, path, area, visibility FROM item_changes
            UNION ALL
            SELECT {$revisions}, id, 'item_revisions', organisation_id, company_id, product_id, path, area, visibility FROM item_revisions
            UNION ALL
            SELECT {$proposals}, proposals.id, 'proposals', proposals.organisation_id, proposals.company_id, proposals.product_id,
                proposals.path, COALESCE(proposals.area, base_item.area), COALESCE(base_item.visibility, 'internal')
            FROM proposals LEFT JOIN items base_item
                ON base_item.organisation_id = proposals.organisation_id AND base_item.source_id = proposals.source_id
                AND base_item.path = proposals.path
            UNION ALL
            SELECT {$sources}, id, 'sources', organisation_id, company_id, product_id, path, NULL, default_visibility FROM sources
            UNION ALL
            SELECT {$gaps}, id, 'gap_reports', organisation_id, company_id, product_id, NULL, NULL, 'internal' FROM gap_reports
            UNION ALL
            SELECT {$organisations}, id, 'organisations', id, NULL, NULL, NULL, NULL, 'public' FROM organisations
            UNION ALL
            SELECT {$companies}, id, 'companies', organisation_id, id, NULL, NULL, NULL, 'public' FROM companies
            UNION ALL
            SELECT {$products}, products.id, 'products', companies.organisation_id, companies.id, products.id, NULL, NULL, 'public'
                FROM products INNER JOIN companies ON companies.id = products.company_id
            UNION ALL
            SELECT {$apiKeys}, api_keys.id, 'api_keys', principals.organisation_id,
                COALESCE(key_products.company_id, key_companies.id), key_products.id, NULL, NULL, 'public'
                FROM api_keys INNER JOIN principals ON principals.id = api_keys.owner_principal_id
                LEFT JOIN products key_products ON api_keys.scope_type = 'product' AND key_products.id = api_keys.scope_id
                LEFT JOIN companies key_companies ON api_keys.scope_type = 'company' AND key_companies.id = api_keys.scope_id
            UNION ALL
            SELECT {$organisationScope}, id, 'scope-organisations', id, NULL, NULL, '', NULL, 'restricted' FROM organisations
            UNION ALL
            SELECT {$companyScope}, id, 'scope-companies', organisation_id, id, NULL, '', NULL, 'restricted' FROM companies
            UNION ALL
            SELECT {$productScope}, products.id, 'scope-products', companies.organisation_id, companies.id, products.id, '', NULL, 'restricted'
                FROM products INNER JOIN companies ON companies.id = products.company_id
            SQL);

        DB::statement(<<<'SQL'
            CREATE VIEW brain_perimeter_product_scope AS
            SELECT records.record_key, companies.organisation_id, products.id AS product_id
            FROM products INNER JOIN companies ON companies.id = products.company_id
            INNER JOIN brain_perimeter_records records ON records.organisation_id = companies.organisation_id AND records.product_id = products.id
            UNION ALL
            SELECT records.record_key, companies.organisation_id, products.id
            FROM products INNER JOIN companies ON companies.id = products.company_id
            INNER JOIN brain_perimeter_records records ON records.organisation_id = companies.organisation_id AND records.product_id IS NULL
                AND (records.company_id = companies.id OR records.company_id IS NULL)
            WHERE products.inherits_from_parent = TRUE AND records.record_type IN ('items', 'item_aliases', 'item_changes', 'item_revisions', 'proposals')
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS brain_perimeter_product_scope');
        DB::statement('DROP VIEW IF EXISTS brain_perimeter_company_scope');
        DB::statement('DROP VIEW IF EXISTS brain_perimeter_organisation_scope');
        DB::statement('DROP VIEW IF EXISTS brain_perimeter_records');
    }
};
