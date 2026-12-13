<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Forward-only schema for Instituta tenancy, ACL, index graph and ops hooks (kickoff §3.1–3.5).
 *
 * Additive beta migrations are folded here until the first stable release.
 */
return new class extends Migration
{
    private const int UUID_LENGTH = 36;

    public function up(): void
    {
        Schema::create('organisations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('slug')->unique();
            $table->string('name');
            $table->boolean('is_personal')->default(false);
            $this->addNativePublishingSettings($table);
            $table->datetimes();
        });

        Schema::create('companies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->string('slug');
            $table->string('name');
            $table->string('kind');
            $table->string('logo_path')->nullable();
            $this->addNativePublishingSettings($table);
            $table->datetimes();

            $table->unique(['organisation_id', 'slug']);
            $table->unique(['organisation_id', 'id'], 'companies_org_id_unique');
            $table->index('kind');
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('slug');
            $table->string('logo_path')->nullable();
            $table->string('name');
            $table->boolean('inherits_from_parent')->default(true);
            $this->addNativePublishingSettings($table);
            $table->datetimes();

            $table->unique(['company_id', 'slug']);
            $table->unique(['company_id', 'id'], 'products_company_id_unique');
        });

        Schema::create('organisation_invitations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->string('email');
            $table->json('roles');
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->foreignId('invited_by_user_id')->index()->constrained('users')->cascadeOnDelete();
            $table->dateTime('expires_at');
            $table->dateTime('accepted_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->index(['organisation_id', 'email']);
        });

        Schema::create('product_groups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->string('slug');
            $table->string('name');
            $table->datetimes();

            $table->unique(['organisation_id', 'slug']);
        });

        Schema::create('product_group_product', function (Blueprint $table): void {
            $table->foreignUuid('product_group_id')->constrained('product_groups')->cascadeOnDelete();
            $table->foreignUuid('product_id')->index()->constrained('products')->cascadeOnDelete();
            $table->datetimes();

            $table->primary(['product_group_id', 'product_id']);
        });

        $connection = Schema::getConnection();
        $hasIndexedPerimeterKeys = $connection->getDriverName() === 'mysql';
        $uuidAsText = static fn (string $column): string => match ($connection->getDriverName()) {
            'pgsql' => "{$column}::text",
            'mysql', 'mariadb' => "CAST({$column} AS CHAR(36))",
            default => $column,
        };
        $externalIdCollation = $connection instanceof MySqlConnection
            ? ($connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin')
            : null;

        Schema::create('principals', function (Blueprint $table) use ($uuidAsText, $externalIdCollation): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->nullable()->index()->constrained('organisations')->restrictOnDelete();
            $table->string('type', 32);
            $table->foreignId('user_id')->nullable()->index()->constrained('users')->restrictOnDelete();
            // Self-FK added after create: PostgreSQL rejects inline self-references on UUID PKs.
            $table->uuid('owner_principal_id')->nullable()->index();
            $table->string('name');
            $table->foreignId('created_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->dateTime('expires_at')->nullable()->index();
            $table->dateTime('deactivated_at')->nullable()->index();
            $table->string('deactivation_reason', 32)->nullable();
            $source = $table->string('source', 96)->nullable();

            if ($externalIdCollation !== null) {
                $source->collation($externalIdCollation);
            }

            $table->uuid('source_connection_public_id')->nullable();
            $externalId = $table->string('external_id')->nullable();

            if ($externalIdCollation !== null) {
                $externalId->collation($externalIdCollation);
            }

            $table->json('metadata')->nullable();
            $table->datetimes();
            $table->string('organisation_key', 36)->storedAs("COALESCE({$uuidAsText('organisation_id')}, '')");
            $table->string('source_connection_key', 36)->storedAs("COALESCE({$uuidAsText('source_connection_public_id')}, '')");
            $table->string('instance_type', 32)->nullable()->storedAs('CASE WHEN organisation_id IS NULL AND user_id IS NULL THEN type END');

            $table->unique(['organisation_key', 'user_id'], 'principals_membership_unique');
            $table->unique(['organisation_key', 'source', 'source_connection_key', 'external_id'], 'principals_organisation_source_external_unique');
            $table->index(['organisation_id', 'type']);
            $table->unique(['organisation_id', 'id'], 'principals_org_id_unique');
        });

        Schema::table('principals', function (Blueprint $table): void {
            $table->foreign('owner_principal_id')
                ->references('id')
                ->on('principals')
                ->restrictOnDelete();
        });

        Schema::create('api_keys', function (Blueprint $table) use ($externalIdCollation): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->text('description')->nullable();
            $keyPrefix = $table->string('key_prefix', 32)->unique();
            $keyHash = $table->string('key_hash')->unique();
            $table->unsignedSmallInteger('token_version')->default(1);
            $table->string('hash_algorithm', 16)->default('sha256');
            $previousKeyPrefix = $table->string('previous_key_prefix', 32)->nullable()->index();
            $previousKeyHash = $table->string('previous_key_hash')->nullable();
            $table->dateTime('previous_key_valid_until')->nullable();
            $table->string('credential_kind', 16)->default('api_key');
            // Fleet: restrict (or null + revoke) — never cascade-erase keys with the principal.
            $table->foreignUuid('owner_principal_id')->index()->constrained('principals')->restrictOnDelete();
            $table->foreignUuid('organisation_id')->nullable()->index()->constrained('organisations')->restrictOnDelete();
            $table->foreignUuid('ceiling_principal_id')->nullable()->index()->constrained('principals')->restrictOnDelete();
            $table->unsignedBigInteger('ceiling_version')->default(1);
            $table->foreignId('created_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->string('scope_type');
            $table->uuid('scope_id');
            $table->string('role');
            $table->string('max_visibility');
            $table->json('areas')->nullable();
            $table->json('path_prefixes')->nullable();
            $table->json('scopes');
            $table->json('ip_allowlist')->nullable();
            $table->json('restrictions')->nullable();
            $table->unsignedInteger('rate_limit_per_minute')->nullable();
            $table->unsignedInteger('rate_limit_per_day')->nullable();
            $table->unsignedInteger('rate_limit_per_month')->nullable();
            $table->json('metadata')->nullable();
            $table->dateTime('expires_at')->nullable()->index();
            $table->dateTime('expiry_notified_at')->nullable();
            $table->dateTime('expiry_notice_claimed_at')->nullable();
            $expiryNoticeClaimToken = $table->string('expiry_notice_claim_token', 64)->nullable();
            $table->dateTime('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->string('last_used_user_agent', 512)->nullable();
            $table->dateTime('last_rotated_at')->nullable();
            $table->dateTime('exposed_at')->nullable()->index();
            $table->string('exposure_source', 64)->nullable();
            $table->dateTime('revoked_at')->nullable()->index();
            $table->foreignId('revoked_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->string('revocation_reason', 32)->nullable();
            $table->text('revocation_note')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->index(['scope_type', 'scope_id']);
            $table->index(['credential_kind', 'revoked_at']);
            // OAuth grants share the credential ceiling and audit/session identifier.
            $table->uuid('oauth_client_id')->nullable()->index();
            $table->json('oauth_resource_scopes')->nullable();
            $table->string('oauth_revocation_reason', 32)->nullable();

            if ($externalIdCollation !== null) {
                foreach ([$keyPrefix, $keyHash, $previousKeyPrefix, $previousKeyHash, $expiryNoticeClaimToken] as $caseExactColumn) {
                    $caseExactColumn->collation($externalIdCollation);
                }
            }
        });

        Schema::create('embedding_models', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('version');
            $table->unsignedInteger('dimensions');
            $table->datetimes();

            $table->unique(['name', 'version']);
        });

        Schema::create('git_credentials', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->string('name');
            $table->string('host');
            $table->string('kind');
            $table->string('username')->nullable();
            $table->text('secret');
            $table->string('secret_hint', 4);
            $table->boolean('is_read_only')->default(false);
            $table->dateTime('expires_at');
            $table->dateTime('last_used_at')->nullable();
            $table->foreignId('created_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->datetimes();

            $table->index(['organisation_id', 'host']);
            $table->index('expires_at');
        });

        $this->createConnectorRegistrations($uuidAsText);

        Schema::create('sources', function (Blueprint $table) use ($uuidAsText): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->constrained('organisations');
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies');
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products');
            $table->foreignUuid('git_credential_id')->nullable()->index()->constrained('git_credentials')->nullOnDelete();
            $table->string('scope_type');
            $table->string('name');
            $table->string('provider', 32);
            $table->string('remote_url')->nullable();
            $table->string('local_path')->nullable();
            $table->string('ref')->nullable();
            $table->unsignedSmallInteger('sync_interval_minutes')->nullable();
            $table->text('webhook_secret')->nullable();
            $table->string('path')->nullable();
            $table->string('adapter');
            $table->string('default_visibility');
            $table->string('trust_level', 16)->default('untrusted');
            $table->string('maximum_trust_level', 16)->default('untrusted');
            $table->boolean('is_shared')->default(false);
            $table->string('last_synced_commit')->nullable();
            $table->string('sync_status')->default('idle');
            $table->dateTime('last_synced_at')->nullable();
            $table->json('last_sync_report')->nullable();
            $table->datetimes();
            $table->uuid('personal_data_consent_id')->nullable();

            $table->index(['organisation_id', 'company_id', 'product_id']);
            $table->index('sync_status');

            $table->uuid('connection_id')->nullable();
            $table->json('settings')->default(new Expression("('{\"schema_version\":1}')"));
            $this->digest($table, 'selection_key')->nullable();
            $this->scopeKeys($table, $uuidAsText);
            $table->string('access_mode', 32)->default('local');
            $table->string('ingest_state', 32)->default('active');
            $table->string('content_state', 32)->default('hidden');
            $table->unsignedBigInteger('config_version')->default(0);
            $table->unsignedBigInteger('binding_generation')->default(0);
            $table->unsignedBigInteger('sync_generation')->default(0);
            $table->dateTime('sync_lease_until')->nullable();
            $table->dateTime('next_sync_at')->nullable();
            $table->dateTime('access_verified_at')->nullable();
            $table->dateTime('access_valid_until')->nullable();
            $table->string('acl_mode', 32)->default('copy');
            $table->string('use_policy', 32)->default('unapproved');
            $table->boolean('native_always_review')->default(false);

            $table->unique(['organisation_id', 'id'], 'sources_org_id_unique');
            $table->unique(['organisation_id', 'company_key', 'product_key', 'provider', 'selection_key'], 'sources_selection_unique');
            $table->foreign(['organisation_id', 'connection_id'], 'sources_connection_fk')->references(['organisation_id', 'id'])->on('source_connections');
            $table->index(['organisation_id', 'connection_id'], 'sources_connection_fk_index');
            $table->index(['connection_id', 'selection_key'], 'sources_connection_selection_index');
            $table->index(['ingest_state', 'next_sync_at'], 'sources_next_sync_index');
            $table->index(['content_state', 'access_valid_until'], 'sources_access_expiry_index');
        });

        Schema::create('source_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('source_id')->constrained('sources')->cascadeOnDelete();
            $table->string('label');
            $table->string('commit');
            $table->datetimes();

            $table->unique(['source_id', 'label']);
        });

        Schema::create('source_references', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignUuid('source_id')->index()->constrained('sources')->cascadeOnDelete();
            $table->foreignUuid('source_version_id')->nullable()->index()->constrained('source_versions')->nullOnDelete();
            $table->string('pinned_commit')->nullable();
            $table->datetimes();

            $table->unique(['product_id', 'source_id']);
        });

        Schema::create('items', function (Blueprint $table) use ($externalIdCollation, $hasIndexedPerimeterKeys): void {
            $table->uuid('id')->primary();
            if ($hasIndexedPerimeterKeys) {
                $this->addPerimeterKey($table, 'items:');
            }
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->cascadeOnDelete();
            $table->foreignUuid('source_id')->constrained('sources')->cascadeOnDelete();
            $this->exactString($table, 'path', 255, $externalIdCollation);
            $stableKey = $table->string('stable_key');

            if ($externalIdCollation !== null) {
                $stableKey->collation($externalIdCollation);
            }
            $table->string('type');
            $table->string('area');
            $table->string('title');
            $table->text('summary')->nullable();
            $table->string('visibility');
            $table->string('trust_level', 16)->default('untrusted');
            $table->string('severity', 8)->nullable();
            $table->json('applies_to')->nullable();
            $table->string('status', 16)->default('active')->index();
            $table->string('superseded_by')->nullable();
            $table->string('commit')->nullable();
            $table->string('content_hash');
            $table->string('identity_hash', 64)->nullable();
            $table->text('git_path')->nullable();
            $table->string('git_blob_sha', 64)->nullable();
            $table->string('git_sidecar_sha', 64)->nullable();
            $table->json('git_link_keys')->nullable();
            $table->unsignedInteger('token_estimate')->default(0);
            $table->json('frontmatter')->nullable();
            $table->date('decision_date')->nullable();
            $table->date('effective_date')->nullable();
            $table->date('review_date')->nullable();
            $table->string('resolution_key')->nullable();
            $table->datetimes();
            $table->uuid('personal_data_consent_id')->nullable();

            $table->unsignedBigInteger('revision_generation')->default(0);
            $this->digest($table, 'native_text_hash')->nullable();
            $this->addPersonalContactFields($table, 'items');

            $table->index(['source_id', 'native_text_hash'], 'items_source_native_text_index');
            $table->index(['source_id', 'area'], 'items_source_area_index');
            $table->unique(['source_id', 'path']);
            $table->unique(['source_id', 'stable_key']);
            $table->index(['organisation_id', 'company_id', 'product_id']);
            $table->index(['organisation_id', 'path']);
            $table->index(['stable_key', 'resolution_key']);
            $table->index('visibility');
        });

        Schema::create('vault_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->string('label');
            $table->unsignedBigInteger('sequence')->nullable();
            $table->dateTime('pruned_at')->nullable();
            $table->json('source_commits');
            $table->string('signature')->nullable();
            $table->foreignUuid('sync_source_id')->nullable()->unique()->constrained('sources')->cascadeOnDelete();
            $table->uuid('sync_run_id')->nullable();
            $table->uuid('sync_checkpoint')->nullable();
            $table->uuid('sync_job_id')->nullable()->unique();
            $table->datetimes();

            $table->unique(['organisation_id', 'label']);
            $table->unique(['organisation_id', 'sequence']);
        });

        Schema::create('item_aliases', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // The published vault can still address an item pruned from the draft's live index.
            $table->uuid('item_id');
            $table->foreignUuid('source_id')->index()->constrained('sources')->cascadeOnDelete();
            $table->foreignUuid('organisation_id')->index()->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->cascadeOnDelete();
            $table->string('path');
            $table->string('area');
            $table->string('visibility');
            $table->foreignUuid('vault_version_id')->index()->constrained('vault_versions')->cascadeOnDelete();
            $table->uuid('personal_data_consent_id')->nullable();
            $table->unique(['item_id', 'path', 'vault_version_id']);
        });

        Schema::create('item_sections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('item_id')->constrained('items')->cascadeOnDelete();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->cascadeOnDelete();
            $table->string('anchor');
            $table->string('heading');
            $table->unsignedTinyInteger('level');
            $table->unsignedInteger('position');
            $table->longText('body');
            $table->longText('markdown')->nullable();
            $table->unsignedInteger('token_estimate')->default(0);
            $table->json('blocks')->nullable();
            $table->string('embedding_input_hash', 64);
            $table->datetimes();

            $table->unique(['item_id', 'anchor']);
            $table->index(['item_id', 'position']);
            $table->index(['organisation_id', 'company_id', 'product_id']);
        });

        $hasNativeVector = $connection->getDriverName() === 'pgsql'
            && $connection->table('pg_extension')->where('extname', 'vector')->exists();

        Schema::create('section_embeddings', function (Blueprint $table) use ($hasNativeVector): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('item_section_id')->constrained('item_sections')->cascadeOnDelete();
            $table->foreignUuid('embedding_model_id')->index()->constrained('embedding_models')->cascadeOnDelete();
            $table->string('content_hash', 64);

            if ($hasNativeVector) {
                $table->vector('vector');
            } else {
                $table->jsonb('vector');
            }

            $table->dateTime('embedded_at');
            $table->unique(['item_section_id', 'embedding_model_id']);
        });

        $this->createSearchIndexes();

        Schema::create('structured_tables', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('item_id')->constrained('items')->cascadeOnDelete();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->cascadeOnDelete();
            $table->string('table_key');
            $table->json('columns');
            $table->unsignedInteger('position')->default(0);
            $table->datetimes();

            $table->unique(['item_id', 'table_key']);
            $table->index(['organisation_id', 'company_id', 'product_id']);
        });

        Schema::create('structured_rows', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('structured_table_id')->constrained('structured_tables')->cascadeOnDelete();
            $table->foreignUuid('item_id')->index()->constrained('items')->cascadeOnDelete();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->cascadeOnDelete();
            $table->json('values');
            $table->unsignedInteger('position')->default(0);
            $table->datetimes();

            $table->index(['organisation_id', 'company_id', 'product_id']);
            $table->index(['structured_table_id', 'position']);
        });

        // A portable VARCHAR keeps the same closed vocabulary as the previous SQL enums.
        $this->createWithCheck('item_links', 'item_links_vocabulary_check', <<<'SQL'
            relation in ('links_to', 'embeds', 'supersedes', 'implements', 'applies_to', 'contradicts', 'depends_on', 'references', 'clarifies', 'related')
                and origin in ('explicit', 'derived')
            SQL, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('from_item_id')->constrained('items')->cascadeOnDelete();
            $table->foreignUuid('to_item_id')->nullable()->index()->constrained('items')->nullOnDelete();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->cascadeOnDelete();
            $table->string('target');
            $table->longText('raw_target')->nullable();
            $table->string('relation', 32);
            $table->string('origin', 32)->default('derived');
            $table->datetimes();

            $table->index(['from_item_id', 'relation']);
            $table->index(['organisation_id', 'company_id', 'product_id']);
        });

        Schema::create('item_revisions', function (Blueprint $table) use ($externalIdCollation, $hasIndexedPerimeterKeys): void {
            $table->uuid('id');
            $table->primary('id');
            if ($hasIndexedPerimeterKeys) {
                $this->addPerimeterKey($table, 'item_revisions:');
            }
            // A removal from the live index preserves history. Source or scope erasure removes it.
            $table->uuid('item_id')->index();
            $table->foreignUuid('source_id')->index()->constrained('sources')->cascadeOnDelete();
            $table->foreignUuid('organisation_id')->index()->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->cascadeOnDelete();
            $stableKey = $table->string('stable_key');

            if ($externalIdCollation !== null) {
                $stableKey->collation($externalIdCollation);
            }
            $table->string('path');
            $table->string('area');
            $table->string('visibility');
            $table->string('trust_level', 16)->default('untrusted');
            $table->string('severity', 8)->nullable();
            $table->string('revision_hash', 64);
            $table->string('type');
            $table->string('resolution_key')->nullable();
            $table->string('status', 16)->default('active');
            $table->date('effective_date')->nullable();
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->json('metadata');
            $table->dateTime('created_at');
            $table->uuid('personal_data_consent_id')->nullable();

            $table->unsignedBigInteger('binding_generation')->default(0);
            $table->unsignedBigInteger('revision_generation')->default(0);
            $table->dateTime('withdrawn_at')->nullable();
            $table->longText('native_markdown')->nullable();
            $table->string('native_action', 32)->nullable();
            $table->uuid('proposal_id')->nullable()->index();
            $table->foreignUuid('restored_from_revision_id')->nullable()->index()->constrained('item_revisions')->nullOnDelete();
            $this->addPersonalContactFields($table, 'item_revisions');

            $table->unique(['item_id', 'binding_generation', 'revision_generation', 'revision_hash'], 'item_revisions_generation_hash_unique');
            $table->unique(['organisation_id', 'source_id', 'id'], 'item_revisions_org_source_id_unique');
            $table->index(['source_id', 'stable_key']);
        });

        $this->createConnectorProgress($uuidAsText);
        $this->createConnectorRecords($uuidAsText);
        $this->createNativeReviewAndErasureTables($uuidAsText, $externalIdCollation);

        Schema::create('vault_version_items', function (Blueprint $table): void {
            $table->foreignUuid('vault_version_id')->constrained('vault_versions')->cascadeOnDelete();
            $table->uuid('item_id');
            $table->foreignUuid('item_revision_id')->index()->constrained('item_revisions')->cascadeOnDelete();
            $table->primary(['vault_version_id', 'item_id']);
        });

        Schema::create('context_freezes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->nullOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->nullOnDelete();
            $table->foreignUuid('vault_version_id')->index()->constrained('vault_versions')->restrictOnDelete();
            $table->text('reason');
            $table->foreignUuid('frozen_by_principal_id')->index()->constrained('principals')->restrictOnDelete();
            $table->dateTime('frozen_at');
            $table->dateTime('lifted_at')->nullable();
            $table->datetimes();

            $table->index(['organisation_id', 'company_id', 'product_id']);
            $table->index('lifted_at');
        });

        Schema::create('agent_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('api_key_id')->index()->constrained('api_keys')->cascadeOnDelete();
            $table->string('scope_type');
            $table->uuid('scope_id');
            $table->foreignUuid('vault_version_id')->index()->constrained('vault_versions')->restrictOnDelete();
            $table->dateTime('started_at')->index();
            $table->dateTime('invalidated_at')->nullable();
            $table->datetimes();

            $table->index(['scope_type', 'scope_id']);
            $table->index('invalidated_at');
        });

        Schema::create('contract_calls', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('principal_id')->nullable()->index()->constrained('principals')->nullOnDelete();
            $table->foreignUuid('api_key_id')->nullable()->index()->constrained('api_keys')->nullOnDelete();
            $table->foreignUuid('agent_session_id')->nullable()->index()->constrained('agent_sessions')->nullOnDelete();
            $table->string('tool_or_endpoint');
            $table->string('scope_type');
            $table->uuid('scope_id');
            $table->foreignUuid('organisation_id')->nullable()->index()->constrained('organisations')->nullOnDelete();
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->nullOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->nullOnDelete();
            $table->json('item_ids')->nullable();
            $table->unsignedInteger('token_estimate')->nullable();
            $table->dateTime('called_at');
            $table->datetimes();

            $table->index(['scope_type', 'scope_id']);
            $table->index('called_at');
        });

        /*
         * The unique key spans three strings and a UUID. At string(255) they cost 3 × 1020 + 144
         * bytes under utf8mb4, past InnoDB's 3072-byte limit (#356); at 64 characters the key is
         * 3 × 256 + 144 = 872 bytes. The columns hold a ScopeTypeEnum value, a QuotaMetricEnum
         * value and a period name, all short identifiers.
         */
        Schema::create('quotas', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('scope_type', 64);
            $table->uuid('scope_id');
            $table->string('metric', 64);
            $table->unsignedBigInteger('limit_value');
            $table->string('period', 64);
            $table->datetimes();

            $table->unique(['scope_type', 'scope_id', 'metric', 'period']);
        });

        Schema::create('quota_usages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('quota_id')->constrained('quotas')->cascadeOnDelete();
            $table->unsignedBigInteger('used')->default(0);
            $table->dateTime('period_start');
            $table->dateTime('period_end');
            $table->datetimes();

            $table->unique(['quota_id', 'period_start']);
        });

        Schema::create('offboarding_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->index()->constrained('companies')->cascadeOnDelete();
            $table->string('status');
            $table->string('export_path')->nullable();
            $table->string('export_index_hash', 64)->nullable();
            $table->dateTime('requested_at');
            $table->dateTime('erased_at')->nullable();
            $table->datetimes();

            $table->index('status');
        });

        Schema::create('connected_systems', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('system');
            $table->string('base_url');
            $table->datetimes();

            $table->unique(['product_id', 'system']);
        });
    }

    private function createConnectorRegistrations(Closure $uuidAsText): void
    {
        Schema::create('provider_apps', function (Blueprint $table) use ($uuidAsText): void {
            $this->connectorRow($table);
            $table->foreignUuid('organisation_id')->nullable()->index()->constrained('organisations');
            $table->string('organisation_key', 36)->storedAs("COALESCE({$uuidAsText('organisation_id')}, '')");
            $table->string('provider', 32);
            $table->string('authority', 512);
            $this->digest($table, 'authority_key');
            $this->digest($table, 'app_key');
            $table->json('registration_settings');
            $table->json('ingress_settings');
            $table->text('client_secret_ciphertext')->nullable();
            $table->longText('private_key_ciphertext')->nullable();
            $table->longText('previous_private_key_ciphertext')->nullable();
            $table->string('state', 32);
            $table->unsignedBigInteger('credential_version')->default(0);
            $table->dateTime('rotated_at')->nullable();
            $table->dateTime('previous_key_valid_until')->nullable();
            $table->dateTime('rate_limited_until')->nullable();

            $table->unique(['organisation_key', 'provider', 'authority_key', 'app_key'], 'provider_apps_identity_unique');
            $table->index(['state', 'previous_key_valid_until'], 'provider_apps_key_expiry_index');
            $table->index(['state', 'rate_limited_until'], 'provider_apps_backoff_index');
        });

        Schema::create('source_connections', function (Blueprint $table) use ($uuidAsText): void {
            $this->connectorRow($table);
            $table->foreignUuid('organisation_id')->index()->constrained('organisations');
            $table->uuid('company_id')->nullable();
            $table->uuid('product_id')->nullable();
            $table->uuid('owner_principal_id')->nullable();
            $table->foreignId('created_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->foreignUuid('provider_app_id')->nullable()->index()->constrained('provider_apps');
            $this->scopeKeys($table, $uuidAsText);
            $table->string('owner_key', 36)->storedAs("COALESCE({$uuidAsText('owner_principal_id')}, '')");
            $table->string('provider_app_key', 36)->storedAs("COALESCE({$uuidAsText('provider_app_id')}, '')");
            $table->string('provider', 32);
            $table->string('usage', 32);
            $table->string('auth_kind', 32);
            $table->string('authority', 512);
            $this->digest($table, 'authority_key');
            $this->digest($table, 'resource_key');
            $this->digest($table, 'account_key');
            $table->text('account_id_ciphertext')->nullable();
            $this->digest($table, 'push_account_key')->nullable();
            $this->digest($table, 'grant_boundary_key')->nullable();
            $this->digest($table, 'refresh_fingerprint')->nullable()->unique('source_conn_refresh_fingerprint_unique');
            $table->string('name');
            $table->json('granted_scopes');
            $table->text('auth_options_ciphertext')->nullable();
            $table->text('access_token_ciphertext')->nullable();
            $table->text('refresh_token_ciphertext')->nullable();
            $table->string('secret_hint', 4)->nullable();
            $table->boolean('is_read_only')->nullable();
            $table->dateTime('access_expires_at')->nullable();
            $table->dateTime('refresh_expires_at')->nullable();
            $table->dateTime('last_used_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->dateTime('next_refresh_at')->nullable();
            $table->dateTime('rate_limited_until')->nullable();
            $table->string('state', 32);
            $table->unsignedBigInteger('credential_version')->default(0);
            $table->unsignedBigInteger('authorisation_version')->default(0);
            $table->string('revocation_state', 32)->nullable();
            $table->dateTime('revocation_due_at')->nullable();
            $table->dateTime('revocation_expires_at')->nullable();
            $table->text('revocation_ciphertext')->nullable();

            $this->scopeForeignKeys($table, 'source_conn');
            $table->foreign(['organisation_id', 'owner_principal_id'], 'source_conn_owner_fk')->references(['organisation_id', 'id'])->on('principals');
            $table->index(['organisation_id', 'owner_principal_id'], 'source_conn_owner_fk_index');
            $table->unique(['organisation_id', 'id'], 'source_conn_org_id_unique');
            $table->unique(['organisation_id', 'company_key', 'product_key', 'owner_key', 'provider_app_key', 'usage', 'provider', 'auth_kind', 'authority_key', 'resource_key', 'account_key'], 'source_conn_identity_unique');
            $table->index(['provider_app_id', 'account_key'], 'source_conn_app_account_index');
            $table->index(['provider_app_id', 'push_account_key'], 'source_conn_app_push_account_index');
            $table->index(['grant_boundary_key', 'state'], 'source_conn_grant_boundary_index');
            $table->index(['owner_principal_id', 'state'], 'source_conn_owner_state_index');
            $table->index(['state', 'next_refresh_at'], 'source_conn_refresh_index');
            $table->index(['state', 'rate_limited_until'], 'source_conn_backoff_index');
            $table->index(['revocation_state', 'revocation_due_at'], 'source_conn_revocation_index');
        });
    }

    private function createConnectorProgress(Closure $uuidAsText): void
    {
        $this->createWithCheck('source_sync_cursors', 'source_cursor_owner_check', '
            (case when source_id is null then 0 else 1 end) + (case when connection_id is null then 0 else 1 end) = 1
        ', function (Blueprint $table): void {
            $this->connectorRow($table);
            $table->foreignUuid('organisation_id')->index()->constrained('organisations');
            $table->uuid('source_id')->nullable();
            $table->uuid('connection_id')->nullable();
            $this->digest($table, 'stream_key');
            $table->string('cursor_kind', 32);
            $table->longText('checkpoint_ciphertext')->nullable();
            $table->longText('continuation_ciphertext')->nullable();
            $table->uuid('run_id')->nullable();
            $table->unsignedBigInteger('generation')->default(0);
            $table->unsignedBigInteger('write_version')->default(0);
            $table->unsignedBigInteger('owner_version')->default(0);
            $table->unsignedBigInteger('feed_sequence')->default(0);
            $table->dateTime('lease_until')->nullable();
            $table->dateTime('next_fetch_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('last_completed_at')->nullable();
            // Laravel has no table-check builder. Add the check in CREATE TABLE for SQLite too.
            $table->string('run_phase', 32);
            $table->longText('baseline_ciphertext')->nullable();

            $table->foreign(['organisation_id', 'source_id'], 'source_cursor_source_fk')->references(['organisation_id', 'id'])->on('sources');
            $table->foreign(['organisation_id', 'connection_id'], 'source_cursor_connection_fk')->references(['organisation_id', 'id'])->on('source_connections');
            $table->index(['organisation_id', 'source_id'], 'source_cursor_source_fk_index');
            $table->index(['organisation_id', 'connection_id'], 'source_cursor_connection_fk_index');
            $table->unique(['organisation_id', 'id'], 'source_cursor_org_id_unique');
            $table->unique(['source_id', 'stream_key'], 'source_cursor_source_stream_unique');
            $table->unique(['connection_id', 'stream_key'], 'source_cursor_connection_stream_unique');
            $table->index(['next_fetch_at'], 'source_cursor_next_fetch_index');
            $table->index(['expires_at'], 'source_cursor_expires_index');
        });

        Schema::create('source_cursor_bindings', function (Blueprint $table): void {
            $this->connectorRow($table);
            $table->uuid('organisation_id');
            $table->uuid('source_id');
            $table->uuid('cursor_id');
            $table->unsignedBigInteger('config_version')->default(0);
            $table->unsignedBigInteger('joined_sequence')->default(0);
            $table->unsignedBigInteger('applied_sequence')->default(0);
            $table->string('state', 32);

            $table->foreign(['organisation_id', 'source_id'], 'source_binding_source_fk')->references(['organisation_id', 'id'])->on('sources')->cascadeOnDelete();
            $table->foreign(['organisation_id', 'cursor_id'], 'source_binding_cursor_fk')->references(['organisation_id', 'id'])->on('source_sync_cursors')->cascadeOnDelete();
            $table->index(['organisation_id', 'source_id'], 'source_binding_source_fk_index');
            $table->index(['organisation_id', 'cursor_id'], 'source_binding_cursor_fk_index');
            $table->unique(['source_id', 'cursor_id'], 'source_binding_source_cursor_unique');
            $table->index(['cursor_id', 'state'], 'source_binding_cursor_state_index');
        });

        $this->createWithCheck('connector_channels', 'connector_channel_owner_check', '
            (case when source_id is null then 0 else 1 end) + (case when connection_id is null then 0 else 1 end)
            + (case when provider_app_id is null then 0 else 1 end) = 1
            and (organisation_id is not null or provider_app_id is not null)
            and (provider_app_id is null or cursor_id is null)
        ', function (Blueprint $table) use ($uuidAsText): void {
            $this->connectorRow($table);
            $table->foreignUuid('organisation_id')->nullable()->index()->constrained('organisations');
            $table->uuid('source_id')->nullable();
            $table->uuid('connection_id')->nullable();
            $table->uuid('provider_app_id')->nullable();
            $table->uuid('cursor_id')->nullable();
            $table->string('provider', 32);
            $table->string('kind', 32);
            $this->digest($table, 'route_key');
            $this->digest($table, 'dedupe_namespace');
            $table->string('organisation_key', 36)->storedAs("COALESCE({$uuidAsText('organisation_id')}, '')");
            $this->digest($table, 'subscription_key')->nullable();
            $this->digest($table, 'resource_key')->nullable();
            $table->unsignedBigInteger('generation')->default(0);
            $table->dateTime('verified_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('renew_after')->nullable();
            $table->dateTime('revoked_at')->nullable();
            // Composite foreign keys skip a row with a null component. Require tenant context for scoped owners.
            $table->string('state', 32);
            $table->longText('verification_config_ciphertext')->nullable();

            $table->foreign(['organisation_id', 'source_id'], 'connector_channel_source_fk')->references(['organisation_id', 'id'])->on('sources');
            $table->foreign(['organisation_id', 'connection_id'], 'connector_channel_connection_fk')->references(['organisation_id', 'id'])->on('source_connections');
            $table->foreign(['provider_app_id'], 'connector_channel_app_fk')->references(['id'])->on('provider_apps');
            $table->foreign(['organisation_id', 'cursor_id'], 'connector_channel_cursor_fk')->references(['organisation_id', 'id'])->on('source_sync_cursors');
            $table->index(['organisation_id', 'source_id'], 'connector_channel_source_fk_index');
            $table->index(['organisation_id', 'connection_id'], 'connector_channel_connection_fk_index');
            $table->index(['provider_app_id'], 'connector_channel_app_fk_index');
            $table->index(['organisation_id', 'cursor_id'], 'connector_channel_cursor_fk_index');
            $table->unique(['route_key', 'organisation_key'], 'connector_channel_route_unique');
            $table->index(['subscription_key'], 'connector_channel_subscription_index');
            $table->index(['state', 'renew_after'], 'connector_channel_renew_index');
            $table->index(['state', 'expires_at'], 'connector_channel_expiry_index');
        });

        Schema::create('connector_deliveries', function (Blueprint $table): void {
            $this->connectorRow($table);
            $table->foreignUuid('channel_id')->index()->constrained('connector_channels')->cascadeOnDelete();
            $this->digest($table, 'dedupe_namespace');
            $this->digest($table, 'delivery_key');
            $table->string('state', 32);
            $table->dateTime('received_at');
            $table->dateTime('purge_after');
            $table->dateTime('processed_at')->nullable();
            $table->text('scratch_ref_ciphertext')->nullable();
            $table->string('outcome_code', 32)->nullable();

            $table->unique(['dedupe_namespace', 'delivery_key'], 'connector_delivery_identity_unique');
            $table->index(['state', 'received_at'], 'connector_delivery_state_received_index');
            $table->index(['purge_after'], 'connector_delivery_purge_index');
        });

        Schema::create('connector_sync_work', function (Blueprint $table): void {
            $this->connectorRow($table);
            $table->uuid('organisation_id');
            $table->uuid('source_id');
            $table->uuid('cursor_id')->nullable();
            $table->uuid('delivery_id')->nullable();
            $this->digest($table, 'work_key');
            $table->unsignedBigInteger('binding_generation')->default(0);
            $table->unsignedBigInteger('config_version')->default(0);
            $table->unsignedBigInteger('authorisation_version')->nullable();
            $table->unsignedBigInteger('feed_sequence')->nullable();
            $table->string('kind', 32);
            $table->string('state', 32);
            $table->longText('hint_ciphertext')->nullable();
            $table->unsignedBigInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at');
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('purge_after')->nullable();
            $table->string('outcome_code', 32)->nullable();

            $table->foreign(['organisation_id', 'source_id'], 'connector_work_source_fk')->references(['organisation_id', 'id'])->on('sources')->cascadeOnDelete();
            $table->foreign(['organisation_id', 'cursor_id'], 'connector_work_cursor_fk')->references(['organisation_id', 'id'])->on('source_sync_cursors');
            $table->foreign(['delivery_id'], 'connector_work_delivery_fk')->references(['id'])->on('connector_deliveries');
            $table->index(['organisation_id', 'source_id'], 'connector_work_source_fk_index');
            $table->index(['organisation_id', 'cursor_id'], 'connector_work_cursor_fk_index');
            $table->unique(['source_id', 'work_key'], 'connector_work_source_key_unique');
            $table->index(['delivery_id', 'state'], 'connector_work_delivery_state_index');
            $table->index(['source_id', 'cursor_id', 'feed_sequence'], 'connector_work_feed_sequence_index');
            $table->index(['state', 'next_attempt_at'], 'connector_work_retry_index');
            $table->index(['purge_after'], 'connector_work_purge_index');
        });
    }

    private function createConnectorRecords(Closure $uuidAsText): void
    {
        Schema::create('source_external_records', function (Blueprint $table): void {
            $this->connectorRow($table);
            $table->uuid('organisation_id');
            $table->uuid('source_id');
            $table->string('record_kind', 32);
            $this->digest($table, 'external_key');
            $table->text('external_id_ciphertext')->nullable();
            $this->digest($table, 'location_key')->nullable();
            $table->uuid('item_id')->nullable();
            $table->uuid('parent_record_id')->nullable();
            $table->uuid('thread_record_id')->nullable();
            $table->string('section_anchor')->nullable();
            $table->string('state', 32);
            $table->uuid('last_seen_run_id')->nullable();
            $table->dateTime('last_seen_at')->nullable();
            $table->dateTime('deleted_at')->nullable();
            $table->dateTime('purge_after')->nullable();
            $table->json('metadata');
            $table->dateTime('access_verified_at')->nullable();
            $table->dateTime('access_valid_until')->nullable();
            $table->string('acl_source', 32);
            $table->string('acl_state', 32);
            $table->unsignedBigInteger('acl_version')->default(0);

            $table->foreign(['organisation_id', 'source_id'], 'source_record_source_fk')->references(['organisation_id', 'id'])->on('sources')->cascadeOnDelete();
            $table->unique(['organisation_id', 'source_id', 'id'], 'source_record_org_source_id_unique');
            $table->foreign(['organisation_id', 'source_id', 'parent_record_id'], 'source_record_parent_fk')->references(['organisation_id', 'source_id', 'id'])->on('source_external_records');
            $table->foreign(['organisation_id', 'source_id', 'thread_record_id'], 'source_record_thread_fk')->references(['organisation_id', 'source_id', 'id'])->on('source_external_records');
            $table->unique(['source_id', 'record_kind', 'external_key'], 'source_record_identity_unique');
            $table->index(['source_id', 'location_key'], 'source_record_location_index');
            $table->index(['source_id', 'item_id'], 'source_record_item_index');
            $table->index(['source_id', 'parent_record_id'], 'source_record_parent_index');
            $table->index(['source_id', 'thread_record_id'], 'source_record_thread_index');
            $table->index(['organisation_id', 'source_id', 'parent_record_id'], 'source_record_parent_fk_index');
            $table->index(['organisation_id', 'source_id', 'thread_record_id'], 'source_record_thread_fk_index');
            $table->index(['source_id', 'state', 'last_seen_run_id'], 'source_record_seen_index');
            $table->index(['state', 'purge_after'], 'source_record_purge_index');
            $table->index(['source_id', 'access_valid_until'], 'source_record_expiry_index');
        });

        Schema::create('source_revision_records', function (Blueprint $table): void {
            $this->connectorRow($table);
            $table->uuid('organisation_id');
            $table->uuid('source_id');
            $table->uuid('record_id');
            $table->uuid('revision_id');

            $table->foreign(['organisation_id', 'source_id', 'record_id'], 'source_rev_record_fk')->references(['organisation_id', 'source_id', 'id'])->on('source_external_records');
            $table->foreign(['organisation_id', 'source_id', 'revision_id'], 'source_rev_revision_fk')->references(['organisation_id', 'source_id', 'id'])->on('item_revisions')->cascadeOnDelete();
            $table->index(['organisation_id', 'source_id', 'record_id'], 'source_rev_record_fk_index');
            $table->index(['organisation_id', 'source_id', 'revision_id'], 'source_rev_revision_fk_index');
            $table->unique(['revision_id', 'record_id'], 'source_rev_revision_record_unique');
            $table->index(['record_id', 'revision_id'], 'source_rev_record_revision_index');
        });

        Schema::create('source_external_record_acl', function (Blueprint $table): void {
            $this->connectorRow($table);
            $table->uuid('organisation_id');
            $table->uuid('source_id');
            $table->uuid('record_id');
            $table->unsignedBigInteger('acl_version')->default(0);
            $table->string('subject_kind', 32);
            $this->digest($table, 'subject_key');
            $table->string('role', 32);
            $table->string('effect', 32);
            $table->dateTime('valid_until')->nullable();

            $table->foreign(['organisation_id', 'source_id', 'record_id'], 'source_record_acl_record_fk')->references(['organisation_id', 'source_id', 'id'])->on('source_external_records')->cascadeOnDelete();
            $table->index(['organisation_id', 'source_id', 'record_id'], 'source_record_acl_record_fk_index');
            $table->unique(['record_id', 'acl_version', 'subject_kind', 'subject_key', 'role', 'effect'], 'source_record_acl_subject_unique');
            $table->index(['organisation_id', 'subject_kind', 'subject_key'], 'source_record_acl_subject_index');
        });

        Schema::create('connector_principal_mappings', function (Blueprint $table) use ($uuidAsText): void {
            $this->connectorRow($table);
            $table->uuid('organisation_id');
            $table->uuid('connection_id');
            $table->string('subject_kind', 32);
            $this->digest($table, 'subject_key');
            $table->uuid('principal_id')->nullable();
            $this->digest($table, 'group_key')->nullable();
            $table->string('principal_key', 36)->storedAs("COALESCE({$uuidAsText('principal_id')}, '')");
            $this->digest($table, 'group_key_normalized')->storedAs("COALESCE(group_key, '')");
            $table->string('state', 32);
            $table->dateTime('valid_until')->nullable();

            $table->foreign(['organisation_id', 'connection_id'], 'connector_mapping_connection_fk')->references(['organisation_id', 'id'])->on('source_connections')->cascadeOnDelete();
            $table->foreign(['organisation_id', 'principal_id'], 'connector_mapping_principal_fk')->references(['organisation_id', 'id'])->on('principals');
            $table->index(['organisation_id', 'connection_id'], 'connector_mapping_connection_fk_index');
            $table->index(['organisation_id', 'principal_id'], 'connector_mapping_principal_fk_index');
            $table->unique(['connection_id', 'subject_kind', 'subject_key', 'principal_key', 'group_key_normalized'], 'connector_mapping_subject_unique');
            $table->index(['connection_id', 'principal_id', 'state'], 'connector_mapping_principal_index');
            $table->index(['connection_id', 'group_key', 'state'], 'connector_mapping_group_index');
        });

        Schema::create('source_record_subjects', function (Blueprint $table) use ($uuidAsText): void {
            $this->connectorRow($table);
            $table->uuid('organisation_id');
            $table->uuid('source_id');
            $table->uuid('record_id');
            $table->uuid('revision_id')->nullable();
            $table->string('revision_key', 36)->storedAs("COALESCE({$uuidAsText('revision_id')}, '')");
            $table->string('subject_kind', 32);
            $this->digest($table, 'subject_digest');

            $table->foreign(['organisation_id', 'source_id', 'record_id'], 'source_subject_record_fk')->references(['organisation_id', 'source_id', 'id'])->on('source_external_records')->cascadeOnDelete();
            $table->foreign(['organisation_id', 'source_id', 'revision_id'], 'source_subject_revision_fk')->references(['organisation_id', 'source_id', 'id'])->on('item_revisions');
            $table->index(['organisation_id', 'source_id', 'record_id'], 'source_subject_record_fk_index');
            $table->index(['organisation_id', 'source_id', 'revision_id'], 'source_subject_revision_fk_index');
            $table->unique(['record_id', 'revision_key', 'subject_kind', 'subject_digest'], 'source_subject_identity_unique');
            $table->index(['organisation_id', 'subject_kind', 'subject_digest'], 'source_subject_lookup_index');
        });

        Schema::create('erasure_suppressions', function (Blueprint $table) use ($uuidAsText): void {
            $this->connectorRow($table);
            $table->foreignUuid('organisation_id')->index()->constrained('organisations');
            $table->uuid('company_id')->nullable();
            $table->uuid('product_id')->nullable();
            $this->scopeKeys($table, $uuidAsText);
            $table->string('provider', 32);
            $this->digest($table, 'authority_key');
            $table->string('suppression_kind', 32);
            $this->digest($table, 'subject_or_record_digest');
            $table->dateTime('expires_at')->nullable();

            $table->unique(['organisation_id', 'company_key', 'product_key', 'provider', 'authority_key', 'suppression_kind', 'subject_or_record_digest'], 'erasure_suppression_identity_unique');
            $table->index(['expires_at'], 'erasure_suppression_expiry_index');
        });
    }

    private function createNativeReviewAndErasureTables(Closure $uuidAsText, ?string $externalIdCollation): void
    {
        $this->createWithCheck('native_review_areas', 'native_review_product_scope_check',
            'product_id is null or company_id is not null', function (Blueprint $table) use ($uuidAsText, $externalIdCollation): void {
                $this->connectorRow($table);
                $table->foreignUuid('organisation_id')->index()->constrained('organisations');
                $table->uuid('company_id')->nullable();
                $table->uuid('product_id')->nullable();
                $this->scopeKeys($table, $uuidAsText);
                $this->exactString($table, 'area', 255, $externalIdCollation);

                $this->scopeForeignKeys($table, 'native_review');
                $table->unique(['organisation_id', 'company_key', 'product_key', 'area'], 'native_review_scope_area_unique');
            });

        Schema::create('erasure_requests', function (Blueprint $table): void {
            $this->connectorRow($table);
            $table->foreignUuid('organisation_id')->nullable()->index()->constrained('organisations');
            $table->string('mode', 32);
            $table->string('status', 32);
            $table->json('steps');
            // The encrypted subject snapshot must survive deletion of the user's account.
            $table->longText('subject')->nullable();
            $table->dateTime('requested_at');
            $table->dateTime('completed_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error_code', 32)->nullable();

            $table->index(['status', 'requested_at'], 'erasure_request_pending_index');
        });
    }

    /**
     * Laravel has no table-check builder. Add the check to its CREATE statement so SQLite and
     * the server databases enforce the same rule from the first write.
     */
    private function createWithCheck(string $name, string $constraint, string $condition, Closure $definition): void
    {
        $connection = Schema::getConnection();

        if ($connection->pretending()) {
            // The schema drift check records ordinary column definitions without executing SQL.
            Schema::create($name, $definition);

            return;
        }

        $statements = $connection->pretend(static fn () => Schema::create($name, $definition));

        foreach ($statements as $index => $statement) {
            $sql = $statement['query'];

            if ($index === 0) {
                $endOfColumns = strrpos($sql, ')');
                if ($endOfColumns === false) {
                    throw new LogicException("Cannot attach a table check to [{$name}].");
                }

                $sql = substr_replace($sql, ", constraint {$constraint} check ({$condition})", $endOfColumns, 0);
            }

            $connection->statement($sql, $statement['bindings']);
        }
    }

    /** Create rows with stable identifiers and UTC instants across engines. */
    private function connectorRow(Blueprint $table): void
    {
        $table->uuid('id')->primary();
        $table->dateTime('created_at');
        $table->dateTime('updated_at');
    }

    /** Use one null sentinel so organisation- and company-level identities are unique. */
    private function scopeKeys(Blueprint $table, Closure $uuidAsText): void
    {
        $table->string('company_key', self::UUID_LENGTH)->storedAs("COALESCE({$uuidAsText('company_id')}, '')");
        $table->string('product_key', self::UUID_LENGTH)->storedAs("COALESCE({$uuidAsText('product_id')}, '')");
    }

    /** Keep scope ancestry in the foreign key and explicitly erase before deleting an owner. */
    private function scopeForeignKeys(Blueprint $table, string $prefix): void
    {
        $table->foreign(['organisation_id', 'company_id'], $prefix.'_company_fk')->references(['organisation_id', 'id'])->on('companies');
        $table->foreign(['company_id', 'product_id'], $prefix.'_product_fk')->references(['company_id', 'id'])->on('products');
        $table->index(['organisation_id', 'company_id'], $prefix.'_company_fk_index');
        $table->index(['company_id', 'product_id'], $prefix.'_product_fk_index');
    }

    /** Compare opaque digests byte for byte and keep their indexes small on MySQL. */
    private function digest(Blueprint $table, string $column): ColumnDefinition
    {
        $digest = $table->char($column, 64);

        if (Schema::getConnection() instanceof MySqlConnection) {
            $digest->charset('ascii')->collation('ascii_bin');
        }

        return $digest;
    }

    /** Paths and area names allow distinct case and accents even on MySQL. */
    private function exactString(Blueprint $table, string $column, int $length, ?string $collation): void
    {
        $value = $table->string($column, $length);

        if ($collation !== null) {
            $value->collation($collation);
        }
    }

    private function addNativePublishingSettings(Blueprint $table): void
    {
        $table->string('native_publish_mode', 32)->nullable();
        $table->boolean('native_four_eyes')->default(false);
    }

    /** Erasing the recorded principal leaves the exception flag set so later reads can fail closed. */
    private function addPersonalContactFields(Blueprint $table, string $prefix): void
    {
        $table->boolean('uses_personal_contact_exception')->default(false);
        $table->uuid('personal_contact_owner_principal_id')->nullable()->index($prefix.'_contact_owner_index');
        $table->foreign('personal_contact_owner_principal_id', $prefix.'_contact_owner_fk')->references('id')->on('principals')->nullOnDelete();
    }

    /** Keep the evaluator's key indexable and out of wildcard reads and revision payloads. */
    private function addPerimeterKey(Blueprint $table, string $prefix): void
    {
        $table->string('perimeter_record_key', strlen($prefix) + self::UUID_LENGTH)
            ->virtualAs("concat('{$prefix}', id)")->invisible()->unique();
    }

    public function down(): void
    {
        $this->dropSearchIndexes();

        Schema::dropIfExists('connected_systems');
        Schema::dropIfExists('offboarding_requests');
        Schema::dropIfExists('quota_usages');
        Schema::dropIfExists('quotas');
        Schema::dropIfExists('contract_calls');
        Schema::dropIfExists('agent_sessions');
        Schema::dropIfExists('context_freezes');
        Schema::dropIfExists('vault_version_items');
        Schema::dropIfExists('erasure_requests');
        Schema::dropIfExists('erasure_suppressions');
        Schema::dropIfExists('native_review_areas');
        Schema::dropIfExists('source_record_subjects');
        Schema::dropIfExists('connector_principal_mappings');
        Schema::dropIfExists('source_external_record_acl');
        Schema::dropIfExists('source_revision_records');
        Schema::dropIfExists('source_external_records');
        Schema::dropIfExists('connector_sync_work');
        Schema::dropIfExists('connector_deliveries');
        Schema::dropIfExists('connector_channels');
        Schema::dropIfExists('source_cursor_bindings');
        Schema::dropIfExists('source_sync_cursors');
        Schema::dropIfExists('item_revisions');
        Schema::dropIfExists('item_links');
        Schema::dropIfExists('structured_rows');
        Schema::dropIfExists('structured_tables');
        Schema::dropIfExists('section_embeddings');
        Schema::dropIfExists('item_sections');
        Schema::dropIfExists('item_aliases');
        Schema::dropIfExists('vault_versions');
        Schema::dropIfExists('items');
        Schema::dropIfExists('source_references');
        Schema::dropIfExists('source_versions');
        Schema::dropIfExists('sources');
        Schema::dropIfExists('source_connections');
        Schema::dropIfExists('provider_apps');
        Schema::dropIfExists('git_credentials');
        Schema::dropIfExists('embedding_models');
        Schema::dropIfExists('api_keys');
        Schema::withoutForeignKeyConstraints(static fn () => Schema::dropIfExists('principals'));
        Schema::dropIfExists('product_group_product');
        Schema::dropIfExists('product_groups');
        Schema::dropIfExists('organisation_invitations');
        Schema::dropIfExists('products');
        Schema::dropIfExists('companies');
        Schema::dropIfExists('organisations');
    }

    /**
     * Full-text search helpers for item_sections (Postgres tsvector with language-neutral
     * `simple` config; SQLite FTS5). MySQL has no search index in v0.1.0.
     */
    private function createSearchIndexes(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE item_sections ADD COLUMN IF NOT EXISTS search_vector tsvector');
            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION instituta_item_sections_search_vector()
                RETURNS trigger AS $$
                BEGIN
                    NEW.search_vector := to_tsvector(
                        'simple',
                        coalesce(NEW.heading, '') || ' ' || coalesce(NEW.body, '')
                    );
                    RETURN NEW;
                END
                $$ LANGUAGE plpgsql
                SQL);
            DB::statement('DROP TRIGGER IF EXISTS item_sections_search_vector_trigger ON item_sections');
            DB::statement(<<<'SQL'
                CREATE TRIGGER item_sections_search_vector_trigger
                BEFORE INSERT OR UPDATE OF heading, body ON item_sections
                FOR EACH ROW
                EXECUTE FUNCTION instituta_item_sections_search_vector()
                SQL);
            DB::statement('CREATE INDEX IF NOT EXISTS item_sections_search_vector_gin ON item_sections USING GIN (search_vector)');

            return;
        }

        if ($driver === 'sqlite') {
            DB::statement('DROP TABLE IF EXISTS item_sections_fts');
            DB::statement(<<<'SQL'
                CREATE VIRTUAL TABLE item_sections_fts USING fts5(
                    section_id UNINDEXED,
                    item_id UNINDEXED,
                    organisation_id UNINDEXED,
                    company_id UNINDEXED,
                    product_id UNINDEXED,
                    title,
                    summary,
                    heading,
                    body
                )
                SQL);
        }
    }

    private function dropSearchIndexes(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS item_sections_search_vector_trigger ON item_sections');
            DB::statement('DROP FUNCTION IF EXISTS instituta_item_sections_search_vector()');
            DB::statement('DROP INDEX IF EXISTS item_sections_search_vector_gin');
            DB::statement('ALTER TABLE item_sections DROP COLUMN IF EXISTS search_vector');

            return;
        }

        if ($driver === 'sqlite') {
            DB::statement('DROP TABLE IF EXISTS item_sections_fts');
        }
    }
};
