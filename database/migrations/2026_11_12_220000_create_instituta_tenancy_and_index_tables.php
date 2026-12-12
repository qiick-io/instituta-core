<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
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
            $table->datetimes();
        });

        Schema::create('companies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->string('slug');
            $table->string('name');
            $table->string('kind');
            $table->string('logo_path')->nullable();
            $table->datetimes();

            $table->unique(['organisation_id', 'slug']);
            $table->index('kind');
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('slug');
            $table->string('logo_path')->nullable();
            $table->string('name');
            $table->boolean('inherits_from_parent')->default(true);
            $table->datetimes();

            $table->unique(['company_id', 'slug']);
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

        Schema::create('sources', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->nullOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->nullOnDelete();
            $table->foreignUuid('git_credential_id')->nullable()->index()->constrained('git_credentials')->nullOnDelete();
            $table->string('scope_type');
            $table->string('name');
            $table->string('provider');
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
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->nullOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->nullOnDelete();
            $table->foreignUuid('source_id')->constrained('sources')->cascadeOnDelete();
            $table->string('path');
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
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->nullOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->nullOnDelete();
            $table->string('anchor');
            $table->string('heading');
            $table->unsignedTinyInteger('level');
            $table->unsignedInteger('position');
            $table->longText('body');
            $table->text('markdown')->nullable();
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
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->nullOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->nullOnDelete();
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
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->nullOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->nullOnDelete();
            $table->json('values');
            $table->unsignedInteger('position')->default(0);
            $table->datetimes();

            $table->index(['organisation_id', 'company_id', 'product_id']);
            $table->index(['structured_table_id', 'position']);
        });

        Schema::create('item_links', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('from_item_id')->constrained('items')->cascadeOnDelete();
            $table->foreignUuid('to_item_id')->nullable()->index()->constrained('items')->nullOnDelete();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->nullOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->nullOnDelete();
            $table->string('target');
            $table->longText('raw_target')->nullable();
            $table->enum('relation', ['links_to', 'embeds', 'supersedes', 'implements', 'applies_to', 'contradicts', 'depends_on', 'references', 'clarifies', 'related']);
            $table->enum('origin', ['explicit', 'derived'])->default('derived');
            $table->datetimes();

            $table->index(['from_item_id', 'relation']);
            $table->index(['organisation_id', 'company_id', 'product_id']);
        });

        Schema::create('item_revisions', function (Blueprint $table) use ($externalIdCollation, $hasIndexedPerimeterKeys): void {
            $table->uuid('id')->primary();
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

            $table->unique(['item_id', 'revision_hash']);
            $table->index(['source_id', 'stable_key']);
        });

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
