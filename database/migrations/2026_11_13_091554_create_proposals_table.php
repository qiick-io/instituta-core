<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brain write proposals (#54). Bodies stay here for later git PR materialisation (#53);
 * they must never appear in contract_calls or the activity log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposal_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organisation_id');
            $table->uuid('source_id');
            $table->uuid('proposed_by_principal_id')->nullable()->index();
            $table->foreignUuid('api_key_id')->nullable()->index()->constrained('api_keys')->nullOnDelete();
            $table->uuid('request_id');
            $table->string('status', 32);
            $table->dateTime('expires_at');
            $table->dateTime('submitted_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->foreign(['organisation_id', 'source_id'], 'proposal_batches_source_fk')->references(['organisation_id', 'id'])->on('sources')->restrictOnDelete();
            $table->foreign(['organisation_id', 'proposed_by_principal_id'], 'proposal_batches_actor_fk')->references(['organisation_id', 'id'])->on('principals')->restrictOnDelete();
            $table->index(['organisation_id', 'proposed_by_principal_id'], 'proposal_batches_actor_fk_index');
            $table->unique(['organisation_id', 'source_id', 'id'], 'proposal_batches_org_source_id_unique');
            $table->unique(['organisation_id', 'source_id', 'api_key_id', 'request_id'], 'proposal_batches_request_unique');
            $table->index(['status', 'expires_at'], 'proposal_batches_expiry_index');
        });

        $connection = Schema::getConnection();
        Schema::create('proposals', function (Blueprint $table) use ($connection): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->index()->constrained('organisations')->cascadeOnDelete();
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->nullOnDelete();
            $table->foreignUuid('product_id')->nullable()->index()->constrained('products')->nullOnDelete();
            $table->string('scope_type');
            $table->uuid('scope_id');
            $table->uuid('source_id')->nullable();
            $table->string('status', 32);
            $table->text('decision_note')->nullable();
            $table->string('action', 32);
            $table->string('stable_key');
            $table->string('title');
            $path = $table->string('path');
            $operationDigest = $table->char('operation_digest', 64)->nullable();

            if ($connection instanceof MySqlConnection) {
                $path->collation($connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin');
                $operationDigest->charset('ascii')->collation('ascii_bin');
            }
            $table->string('area')->nullable();
            $table->foreignUuid('proposed_by_principal_id')->nullable()->index()->constrained('principals')->nullOnDelete();
            $table->foreignUuid('api_key_id')->nullable()->index()->constrained('api_keys')->nullOnDelete();
            // The Idempotency-Key the API key sent (#379): a retry finds this row instead of creating another.
            $table->uuid('idempotency_key')->nullable();
            $table->string('idempotency_fingerprint', 64)->nullable();
            $table->longText('body')->nullable();
            $table->json('frontmatter_changes')->nullable();
            $table->string('base_content_hash', 64)->nullable();
            $table->string('base_commit')->nullable();
            $table->string('section_anchor')->nullable();
            $table->string('base_section_hash', 64)->nullable();
            $table->string('materialisation_status', 32)->nullable();
            $table->unsignedInteger('materialisation_attempt')->default(0);
            $table->string('remote_branch')->nullable();
            $table->string('remote_pr_url')->nullable();
            $table->string('materialised_commit')->nullable();
            $table->foreignUuid('item_revision_id')->nullable()->index()->constrained('item_revisions')->nullOnDelete();
            $table->dateTime('materialised_at')->nullable();
            $table->dateTime('merged_at')->nullable();
            $table->text('materialisation_error')->nullable();
            $table->datetimes();

            $table->index(['scope_type', 'scope_id']);
            $table->uuid('batch_id')->nullable();
            $table->uuid('operation_id')->nullable();
            $table->foreignUuid('base_revision_id')->nullable()->index()->constrained('item_revisions')->nullOnDelete();
            $table->foreignUuid('restore_revision_id')->nullable()->index()->constrained('item_revisions')->nullOnDelete();
            $table->foreignUuid('decided_by_principal_id')->nullable()->index()->constrained('principals')->nullOnDelete();
            $table->foreignUuid('oauth_client_id')->nullable()->index()->constrained('oauth_clients')->nullOnDelete();
            $table->string('client_kind', 32)->nullable();
            $table->string('client_name', 128)->nullable();
            $table->string('publication_method', 16)->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->unsignedInteger('redaction_count')->default(0);
            $table->string('native_routing_reason', 32)->nullable();

            $table->foreign(['organisation_id', 'source_id'], 'proposals_source_fk')->references(['organisation_id', 'id'])->on('sources')->restrictOnDelete();

            // Git proposals may be source-less. Batch children always carry the bound source.
            $table->foreign(['organisation_id', 'source_id', 'batch_id'], 'proposals_batch_fk')->references(['organisation_id', 'source_id', 'id'])->on('proposal_batches')->restrictOnDelete();
            $table->index(['organisation_id', 'source_id', 'batch_id'], 'proposals_batch_fk_index');
            $table->unique(['batch_id', 'operation_id'], 'proposals_batch_operation_unique');
            $table->unique(['batch_id', 'path'], 'proposals_batch_path_unique');
            $table->index(['status', 'expires_at'], 'proposals_status_expiry_index');
            $table->index('stable_key');
            $table->unique(['api_key_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposals');
        Schema::dropIfExists('proposal_batches');
    }
};
