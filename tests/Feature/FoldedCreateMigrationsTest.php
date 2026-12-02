<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

/**
 * Before the first stable release, every add_/alter_ migration is folded into the create_
 * migration of its table (decision 2026-11-20). The .frozen baseline is removed.
 */
it('has only create_ migrations and no frozen baseline', function (): void {
    $migrationDirectory = database_path('migrations');
    $migrationFiles = collect(scandir($migrationDirectory) ?: [])
        ->filter(fn (string $name): bool => str_ends_with($name, '.php'))
        ->values();

    expect($migrationFiles->filter(fn (string $name): bool => (bool) preg_match(
        '/_(add_|align_|alter_|reapply_|use_)/',
        $name,
    )))->toBeEmpty();

    expect(file_exists($migrationDirectory.'/.frozen'))->toBeFalse();
});

it('creates folded columns on a fresh migrate', function (): void {
    expect(Schema::hasColumns('users', [
        'public_id', 'first_name', 'username',
        'last_name',
        'locale',
        'timezone',
        'notification_sound_enabled',
        'two_factor_secret',
    ]))->toBeTrue();

    expect(Schema::hasColumns('companies', ['logo_path']))->toBeTrue();
    expect(Schema::hasColumns('products', ['logo_path']))->toBeTrue();
    expect(Schema::hasColumns('sources', [
        'last_sync_report',
        'sync_interval_minutes',
        'webhook_secret',
    ]))->toBeTrue();
    expect(Schema::hasColumns('items', ['status', 'superseded_by', 'token_estimate']))->toBeTrue();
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
        'merged_at',
    ]))->toBeTrue();
    expect(Schema::hasTable('grants'))->toBeFalse();
    expect(Schema::hasTable('user_group_brain_access'))->toBeFalse();
});
