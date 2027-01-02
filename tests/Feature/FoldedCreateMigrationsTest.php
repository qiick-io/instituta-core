<?php

declare(strict_types=1);

use App\Models\ContractCall;
use App\Models\EmbeddingVersion;
use App\Models\ItemSection;
use App\Models\Source;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Before the first stable release, fold changes into create migrations unless an
 * in-place upgrade must preserve data already on an installed database. Instituta's
 * production holds real data and is never reset, so migrations stay additive and are
 * never edited in place (docs/convention-exceptions.md, C34 in qiick-standards.json).
 */
it('keeps the migration history folded apart from in-place upgrades', function (): void {
    $migrationDirectory = database_path('migrations');
    $migrationFiles = collect(scandir($migrationDirectory) ?: [])
        ->filter(fn (string $name): bool => str_ends_with($name, '.php'))
        ->values();

    expect($migrationFiles->filter(fn (string $name): bool => (bool) preg_match(
        '/_(add_|align_|alter_|extend_|reapply_|use_)/',
        $name,
    ))->values()->all())->toBe([
        '2026_12_03_180000_add_metadata_to_agent_conversation_contexts_table.php',
        '2026_12_14_103659_add_declared_visibility_to_items_table.php',
        '2026_12_14_162029_extend_settings_for_package_adoption.php',
        '2026_12_14_162326_align_existing_schema_with_package_candidates.php',
        '2026_12_15_160000_add_scope_rewrite_id_to_sources.php',
        '2026_12_22_080000_add_browser_session_version_to_users.php',
        '2026_12_22_160000_add_agent_lesson_recall.php',
        '2026_12_22_180000_add_agent_lesson_draft_sources.php',
        '2026_12_22_210000_add_replay_hash_to_proposals.php',
        '2026_12_23_080000_add_identifier_dates_to_users.php',
        '2026_12_23_090000_add_brain_value_dashboard.php',
        '2026_12_23_140000_add_resumable_account_erasure.php',
        '2026_12_23_180000_add_admin_changes_to_review_decisions.php',
        '2026_12_24_110000_add_browser_origin_to_review_decision_sets.php',
        '2026_12_25_180000_add_removes_check_to_review_decision_entries.php',
        '2026_12_25_190000_add_replaced_by_to_api_keys.php',
        '2026_12_26_120000_add_brain_item_omission_counts.php',
        '2026_12_27_100000_add_canonical_lesson_cases.php',
        '2026_12_27_120000_add_materialised_content_hash_to_proposals.php',
        '2026_12_27_130000_add_upload_intake_columns.php',
        '2026_12_27_220000_add_audit_chain_evidence.php',
        '2026_12_29_120000_add_agent_lesson_follow_up_cases.php',
        '2026_12_29_120000_add_confirmation_to_review_decision_sets.php',
        '2026_12_29_130000_add_processing_attempts_to_review_decision_entries.php',
        '2026_12_29_210000_add_bulk_gap_resolutions.php',
        '2026_12_30_080000_add_context_defaults_to_agent_sessions.php',
        '2026_12_30_090000_add_missing_gap_resolution_source_index.php',
        '2026_12_30_100000_add_preparation_to_review_decision_sets.php',
        '2026_12_30_140000_add_agent_response_token_stats.php',
        '2026_12_30_221800_add_type_to_item_changes_table.php',
        '2026_12_31_100000_add_reason_to_agent_lesson_outcomes.php',
        '2026_12_31_180000_add_count_pending_to_agent_lesson_deliveries.php',
        '2027_01_01_090000_add_lesson_revision_to_item_sections.php',
        '2027_01_02_090000_add_graph_revisions_to_organisations.php',
    ]);

    expect(file_exists($migrationDirectory.'/.frozen'))->toBeFalse();
});

it('can reapply the response statistics migration after a rollback', function (): void {
    $call = ContractCall::factory()->create(['response_token_estimate' => 42, 'response_repeated_items' => 0]);
    $migration = require database_path('migrations/2026_12_30_140000_add_agent_response_token_stats.php');
    $migration->down();
    $migration->up();

    $retained = $call->fresh();
    expect((int) $retained->getAttribute('response_token_estimate'))->toBe(42)
        ->and($retained->getAttribute('response_repeated_items'))->toBeNull()
        ->and(Schema::hasIndex('contract_calls', 'contract_calls_response_pending'))->toBeTrue()
        ->and(Schema::hasIndex('brain_response_days', ['product_id', 'day']))->toBeTrue()
        ->and(Schema::hasIndex('brain_response_days', ['organisation_id', 'release_label', 'day']))->toBeTrue();
});

it('can reapply the lesson delivery count marker after a rollback', function (): void {
    $migration = require database_path('migrations/2026_12_31_180000_add_count_pending_to_agent_lesson_deliveries.php');
    $migration->down();
    expect(Schema::hasColumn('agent_lesson_deliveries', 'is_count_pending'))->toBeFalse();
    $migration->up();
    $migration->up();

    expect(Schema::hasColumn('agent_lesson_deliveries', 'is_count_pending'))->toBeTrue()
        ->and(Schema::hasIndex('agent_lesson_deliveries', 'agent_lesson_deliveries_count_pending'))->toBeTrue();
});

it('can reapply the lesson vector ownership migration after a rollback', function (): void {
    $section = ItemSection::factory()->create();
    $model = EmbeddingVersion::factory()->create(['dimensions' => 2]);
    $vector = $section->embeddings()->create([
        'embedding_model_id' => $model->id, 'content_hash' => $section->embedding_input_hash, 'vector' => [1.0, 0.0], 'embedded_at' => now(),
    ]);
    $migration = require database_path('migrations/2027_01_01_090000_add_lesson_revision_to_item_sections.php');
    $migration->down();
    expect(Schema::hasColumn('item_sections', 'lesson_revision_id'))->toBeFalse();
    $migration->up();

    expect(Schema::hasColumn('item_sections', 'lesson_revision_id'))->toBeTrue()
        ->and(Schema::hasIndex('item_sections', ['lesson_revision_id'], 'unique'))->toBeTrue()
        ->and($vector->fresh())->not->toBeNull();
});

it('creates folded columns on a fresh migrate', function (): void {
    expect(Schema::hasColumns('users', [
        'public_id', 'first_name', 'username',
        'last_name',
        'locale',
        'timezone',
        'notification_sound_enabled',
        'two_factor_secret',
        'browser_session_version',
    ]))->toBeTrue();

    expect(Schema::hasColumn('agent_conversation_contexts', 'metadata'))->toBeTrue();
    expect(Schema::hasColumn('agent_lesson_occurrences', 'is_follow_up'))->toBeTrue();
    expect(Schema::hasColumns('agent_sessions', ['context_product_id', 'context_activity_type']))->toBeTrue();
    foreach (['sources', 'items', 'item_revisions', 'item_changes', 'item_aliases'] as $table) {
        expect(Schema::hasColumn($table, 'personal_data_consent_id'))->toBeTrue();
    }

    expect(Schema::hasColumns('companies', ['logo_path']))->toBeTrue();
    expect(Schema::hasColumns('products', ['logo_path']))->toBeTrue();
    expect(Schema::hasColumns('sources', [
        'last_sync_report',
        'scope_rewrite_id',
        'sync_interval_minutes',
        'connection_id',
    ]))->toBeTrue();
    expect(Schema::hasTable('git_credentials'))->toBeFalse()
        ->and(Schema::hasColumn('sources', 'git_credential_id'))->toBeFalse()
        ->and(Schema::hasColumn('sources', 'webhook_secret'))->toBeFalse()
        ->and(Schema::hasColumn('connector_channels', 'verification_config_ciphertext'))->toBeTrue();
    expect(Schema::hasIndex('sources', ['scope_rewrite_company_id']))->toBeTrue()
        ->and(Schema::hasIndex('sources', ['scope_rewrite_product_id']))->toBeTrue();
    expect(Schema::hasColumns('items', ['status', 'superseded_by', 'token_estimate']))->toBeTrue();
    expect(Schema::hasColumn('items', 'declared_visibility'))->toBeTrue();
    expect(Schema::hasColumns('item_sections', [
        'markdown',
        'token_estimate',
        'embedding_input_hash',
    ]))->toBeTrue();
    expect(Schema::hasColumn('item_sections', 'embedding_vector'))->toBeFalse();
    expect(Schema::hasColumns('section_embeddings', ['item_section_id', 'embedding_model_id', 'content_hash', 'vector', 'embedded_at']))->toBeTrue();
    expect(Schema::hasColumns('resource_grants', ['constraints', 'effect', 'user_group_id']))->toBeTrue();
    expect(Schema::hasColumns('resource_grant_terms', ['constraint_name', 'branch', 'operand_type']))->toBeTrue();
    expect(Schema::hasColumns('api_keys', ['organisation_id', 'ceiling_principal_id', 'ceiling_version']))->toBeTrue();
    expect(Schema::hasColumns('activity_log', ['organisation_id']))->toBeTrue();
    expect(Schema::hasColumns('proposals', [
        'decision_note',
        'frontmatter_changes',
        'base_content_hash',
        'materialisation_status',
        'materialisation_attempt',
        'materialised_content_hash',
        'merged_at',
    ]))->toBeTrue();
    expect(Schema::hasTable('grants'))->toBeFalse();
    expect(Schema::hasTable('user_group_brain_access'))->toBeFalse();
    expect(Schema::hasColumn('review_decision_sets', 'confirmation'))->toBeTrue()
        ->and(Schema::hasIndex('review_decision_sets', ['state', 'updated_at']))->toBeTrue();
    expect(Schema::hasColumns('review_decision_entries', ['processing_attempts', 'processing_started_at']))->toBeTrue();
});

it('keeps the move perimeter guard during migration rollback while a rewrite is pending', function (): void {
    Source::factory()->create(['scope_rewrite_id' => Str::uuid7()->toString()]);
    $migration = require database_path('migrations/2026_12_15_160000_add_scope_rewrite_id_to_sources.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Complete queued source moves');
    expect(Schema::hasColumn('sources', 'scope_rewrite_id'))->toBeTrue();
});
