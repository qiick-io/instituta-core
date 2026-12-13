<?php

declare(strict_types=1);

use App\Models\ApiKey;
use App\Models\Company;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Insert the persisted shape without relying on connector models or adapters to prepare the schema.
 *
 * @param  array<string, mixed>  $attributes
 */
function storeConnectorRow(string $table, array $attributes): string
{
    $id = Str::uuid()->toString();
    $instant = '2040-01-02 03:04:05';

    DB::table($table)->insert([
        'id' => $id,
        ...$attributes,
        'created_at' => $instant,
        'updated_at' => $instant,
    ]);

    return $id;
}

/** @param array<string, mixed> $attributes */
function storeConnectorSource(string $organisationId, string $provider, array $attributes = []): string
{
    return storeConnectorRow('sources', [
        'organisation_id' => $organisationId,
        'scope_type' => 'organisation',
        'name' => $provider.' fixture',
        'provider' => $provider,
        'adapter' => 'markdown',
        'default_visibility' => 'internal',
        ...$attributes,
    ]);
}

/** @param array<string, mixed> $attributes */
function storeConnectorConnection(string $organisationId, string $provider, string $authority, array $attributes = []): string
{
    return storeConnectorRow('source_connections', [
        'organisation_id' => $organisationId,
        'provider' => $provider,
        'usage' => 'organisation',
        'auth_kind' => 'oauth',
        'authority' => $authority,
        'authority_key' => hash('sha256', $authority),
        'resource_key' => hash('sha256', ''),
        'account_key' => hash('sha256', 'fixture-account'),
        'name' => 'Read-only fixture',
        'granted_scopes' => json_encode(['read'], JSON_THROW_ON_ERROR),
        'state' => 'active',
        ...$attributes,
    ]);
}

/** @param array<string, mixed> $attributes */
function storeConnectorRecord(string $organisationId, string $sourceId, string $externalId, array $attributes = []): string
{
    return storeConnectorRow('source_external_records', [
        'organisation_id' => $organisationId,
        'source_id' => $sourceId,
        'record_kind' => 'item',
        'external_key' => hash('sha256', $externalId),
        'external_id_ciphertext' => Crypt::encryptString($externalId),
        'state' => 'active',
        'metadata' => json_encode(['schema_version' => 1], JSON_THROW_ON_ERROR),
        'acl_source' => 'inherited',
        'acl_state' => 'pending',
        ...$attributes,
    ]);
}

/** @param array<string, mixed> $attributes */
function storeConnectorRevision(string $organisationId, string $sourceId, string $itemId, array $attributes = []): string
{
    $id = Str::uuid()->toString();
    DB::table('item_revisions')->insert([
        'id' => $id,
        'organisation_id' => $organisationId,
        'source_id' => $sourceId,
        'item_id' => $itemId,
        'stable_key' => $itemId,
        'path' => 'notes/'.$itemId.'.md',
        'area' => 'notes',
        'visibility' => 'internal',
        'revision_hash' => hash('sha256', 'fixture text'),
        'type' => 'note',
        'metadata' => json_encode(['sections' => [['anchor' => 'body']]], JSON_THROW_ON_ERROR),
        'created_at' => '2040-01-02 03:04:05',
        ...$attributes,
    ]);

    return $id;
}

dataset('connected provider records', [
    // Keys match the relevant fields of the upstream selection and pagination responses.
    'GitHub App' => ['github_app', 'github.com', ['repository' => 482, 'ref' => 'refs/heads/main'], 'git_tree', ['sha' => 'AABB0011'], '482:README.md', ['installation' => ['id' => 13]]],
    'Drive' => ['drive', 'www.googleapis.com', ['driveId' => 'Shared1', 'folderId' => 'FolderA'], 'drive_changes', ['nextPageToken' => 'OpaqueDrivePage2'], 'DocumentA', ['version' => '14', 'parents' => ['FolderA']]],
    'Notion' => ['notion', 'api.notion.com', ['data_source_id' => 'source-1'], 'notion_query', ['next_cursor' => 'DatabasePage2', 'has_more' => true], 'PageA', ['parent' => ['type' => 'data_source_id', 'data_source_id' => 'source-1']]],
    'Gmail' => ['gmail', 'gmail.googleapis.com', ['labelIds' => ['Label_2']], 'gmail_history', ['historyId' => '955100', 'pageToken' => 'InboxPage2'], 'MessageA', ['threadId' => 'ThreadA', 'labelIds' => ['Label_2']]],
    'Dropbox' => ['dropbox', 'api.dropboxapi.com', ['namespace_id' => '42', 'path' => '/Handbook'], 'dropbox_list', ['cursor' => 'DropboxPage2', 'has_more' => true], 'id:FileA', ['rev' => '8d3', 'path_lower' => '/handbook/guide.md']],
    'OneDrive' => ['onedrive', 'graph.microsoft.com', ['driveId' => 'DriveA', 'itemId' => 'FolderA'], 'graph_delta', ['@odata.deltaLink' => 'https://graph.microsoft.com/v1.0/me/drive/root/delta?token=DeltaA'], 'DriveItemA', ['eTag' => '"1"', 'parentReference' => ['driveId' => 'DriveA']]],
    'Linear' => ['linear', 'api.linear.app', ['projectId' => 'ProjectA'], 'linear_issues', ['pageInfo' => ['hasNextPage' => true, 'endCursor' => 'LinearPage2']], 'IssueA', ['identifier' => 'DOC-1', 'state' => ['name' => 'Done']]],
    'Todoist' => ['todoist', 'api.todoist.com', ['project_id' => 'ProjectA'], 'todoist_tasks', ['next_cursor' => 'TodoistPage2'], 'TaskA', ['is_completed' => true, 'project_id' => 'ProjectA']],
    'Asana' => ['asana', 'app.asana.com', ['project_gid' => '200'], 'asana_tasks', ['next_page' => ['offset' => 'AsanaPage2']], 'TaskA', ['memberships' => [['project' => ['gid' => '200']]]]],
    'Upstream MCP' => ['mcp', 'https://provider.example/mcp', ['resource' => 'https://provider.example/mcp'], 'mcp_resources', ['nextCursor' => 'McpPage2'], 'notes://manual', ['mimeType' => 'text/markdown']],
]);

it('stores connector selection, resumable progress and published record lineage using the frozen schema', function (
    string $provider,
    string $authority,
    array $selection,
    string $cursorKind,
    array $resumePosition,
    string $externalId,
    array $provenance,
): void {
    $organisationId = Organisation::factory()->create()->id;
    $instant = '2040-01-02 03:04:05';
    $schema = Schema::getTableListing(schemaQualified: false);
    $migrationCount = DB::table('migrations')->count();
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $appId = storeConnectorRow('provider_apps', [
            'provider' => $provider,
            'authority' => $authority,
            'authority_key' => hash('sha256', $authority),
            'app_key' => hash('sha256', 'fixture-registration'),
            'registration_settings' => json_encode(['schema_version' => 1, 'client_id' => 'FixtureApp'], JSON_THROW_ON_ERROR),
            'ingress_settings' => json_encode(['schema_version' => 1], JSON_THROW_ON_ERROR),
            'private_key_ciphertext' => $provider === 'github_app' ? Crypt::encryptString('fixture signing slot') : null,
            'state' => 'active',
        ]);
        $connectionId = storeConnectorConnection($organisationId, $provider, $authority, [
            'provider_app_id' => $appId,
            'auth_kind' => $provider === 'github_app' ? 'installation' : 'oauth',
            'account_id_ciphertext' => Crypt::encryptString($provider === 'github_app' ? '13' : 'AccountA'),
            'refresh_token_ciphertext' => $provider === 'github_app' ? null : Crypt::encryptString('fixture refresh value'),
            'access_expires_at' => $instant,
        ]);
        $sourceId = storeConnectorSource($organisationId, $provider, [
            'connection_id' => $connectionId,
            'access_mode' => 'connection',
            'settings' => json_encode(['schema_version' => 1, ...$selection], JSON_THROW_ON_ERROR),
            'selection_key' => hash('sha256', json_encode([$authority, $selection], JSON_THROW_ON_ERROR)),
            'access_valid_until' => $instant,
        ]);
        $cursorId = storeConnectorRow('source_sync_cursors', [
            'organisation_id' => $organisationId,
            'connection_id' => $connectionId,
            'stream_key' => hash('sha256', $cursorKind),
            'cursor_kind' => $cursorKind,
            'run_phase' => 'catch_up',
            'continuation_ciphertext' => Crypt::encryptString(json_encode($resumePosition, JSON_THROW_ON_ERROR)),
            'feed_sequence' => 2,
            'next_fetch_at' => $instant,
        ]);
        $bindingId = storeConnectorRow('source_cursor_bindings', [
            'organisation_id' => $organisationId,
            'source_id' => $sourceId,
            'cursor_id' => $cursorId,
            'joined_sequence' => 1,
            'applied_sequence' => 2,
            'state' => 'active',
        ]);
        $workId = storeConnectorRow('connector_sync_work', [
            'organisation_id' => $organisationId,
            'source_id' => $sourceId,
            'cursor_id' => $cursorId,
            'work_key' => hash('sha256', $cursorId.':2'),
            'authorisation_version' => 0,
            'feed_sequence' => 2,
            'kind' => 'feed_page',
            'state' => 'applied',
            'hint_ciphertext' => Crypt::encryptString($externalId),
            'next_attempt_at' => $instant,
        ]);

        $item = Item::factory()->create(['source_id' => $sourceId, 'organisation_id' => $organisationId]);
        $recordId = storeConnectorRecord($organisationId, $sourceId, $externalId, [
            'item_id' => $item->id,
            'metadata' => json_encode(['schema_version' => 1, ...$provenance], JSON_THROW_ON_ERROR),
        ]);
        $revisionId = storeConnectorRevision($organisationId, $sourceId, $item->id);
        storeConnectorRow('source_revision_records', [
            'organisation_id' => $organisationId,
            'source_id' => $sourceId,
            'record_id' => $recordId,
            'revision_id' => $revisionId,
        ]);

        $revisionRecord = DB::table('source_revision_records')
            ->join('source_external_records', 'source_external_records.id', '=', 'source_revision_records.record_id')
            ->where('source_revision_records.revision_id', $revisionId)
            ->firstOrFail(['external_id_ciphertext', 'metadata']);
        $cursor = DB::table('source_sync_cursors')->where('id', $cursorId)->firstOrFail();

        expect(DB::table('sources')->where('id', $sourceId)->value('content_state'))->toBe('hidden')
            ->and(json_decode(Crypt::decryptString($cursor->continuation_ciphertext), true, flags: JSON_THROW_ON_ERROR))->toBe($resumePosition)
            ->and((string) $cursor->next_fetch_at)->toBe($instant)
            ->and((int) DB::table('source_cursor_bindings')->where('id', $bindingId)->value('applied_sequence'))->toBe(2)
            ->and(DB::table('connector_sync_work')->where('id', $workId)->value('state'))->toBe('applied')
            ->and(Crypt::decryptString($revisionRecord->external_id_ciphertext))->toBe($externalId)
            ->and(json_decode($revisionRecord->metadata, true, flags: JSON_THROW_ON_ERROR))->toEqual(['schema_version' => 1, ...$provenance])
            ->and(DB::table('migrations')->count())->toBe($migrationCount)
            ->and(Schema::getTableListing(schemaQualified: false))->toBe($schema)
            ->and(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => preg_match('/^\s*(create|alter|drop|rename|truncate)\b/i', $sql) === 1)->all())->toBe([]);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
})->with('connected provider records');

it('stores email forwarding receipts and attachment lineage without retaining the staged MIME body', function (): void {
    $organisationId = Organisation::factory()->create()->id;
    $instant = '2040-01-02 03:04:05';
    $sourceId = storeConnectorSource($organisationId, 'email_in', ['access_mode' => 'inbound']);
    $namespace = hash('sha256', 'logical-forwarding-channel');
    $channelId = storeConnectorRow('connector_channels', [
        'organisation_id' => $organisationId,
        'source_id' => $sourceId,
        'provider' => 'email_in',
        'kind' => 'forwarding_address',
        'state' => 'active',
        'route_key' => hash('sha256', 'opaque-forwarding-address'),
        'dedupe_namespace' => $namespace,
        'verification_config_ciphertext' => Crypt::encryptString('fixture verified forwarder'),
        'verified_at' => $instant,
    ]);
    $delivery = [
        'channel_id' => $channelId,
        'dedupe_namespace' => $namespace,
        'delivery_key' => hash('sha256', 'transport-receipt-1'),
        'state' => 'processed',
        'received_at' => $instant,
        'processed_at' => $instant,
        'purge_after' => '2040-01-03 03:04:05',
    ];
    $deliveryId = storeConnectorRow('connector_deliveries', $delivery);
    expect(fn () => DB::transaction(fn () => storeConnectorRow('connector_deliveries', $delivery)))->toThrow(QueryException::class);

    storeConnectorRow('connector_sync_work', [
        'organisation_id' => $organisationId,
        'source_id' => $sourceId,
        'delivery_id' => $deliveryId,
        'work_key' => hash('sha256', $deliveryId),
        'kind' => 'receipt',
        'state' => 'applied',
        'next_attempt_at' => $instant,
    ]);
    $threadId = storeConnectorRecord($organisationId, $sourceId, 'thread@example.test', ['record_kind' => 'thread']);
    $messageId = storeConnectorRecord($organisationId, $sourceId, 'message@example.test', [
        'record_kind' => 'message', 'thread_record_id' => $threadId, 'section_anchor' => 'message-1',
    ]);
    $item = Item::factory()->create(['source_id' => $sourceId, 'organisation_id' => $organisationId]);
    $attachmentId = storeConnectorRecord($organisationId, $sourceId, 'part-2', [
        'record_kind' => 'attachment', 'parent_record_id' => $messageId, 'item_id' => $item->id,
    ]);
    $revisionId = storeConnectorRevision($organisationId, $sourceId, $item->id);

    foreach ([$messageId, $attachmentId] as $recordId) {
        storeConnectorRow('source_revision_records', [
            'organisation_id' => $organisationId, 'source_id' => $sourceId,
            'record_id' => $recordId, 'revision_id' => $revisionId,
        ]);
    }

    expect(DB::table('source_revision_records')->where('revision_id', $revisionId)->pluck('record_id')->all())->toEqualCanonicalizing([$messageId, $attachmentId])
        ->and(DB::table('source_external_records')->where('id', $attachmentId)->value('parent_record_id'))->toBe($messageId)
        ->and(DB::table('connector_deliveries')->where('id', $deliveryId)->value('scratch_ref_ciphertext'))->toBeNull();
});

it('stores extracted upload text in a native revision and preserves an independent restore chain', function (): void {
    $organisationId = Organisation::factory()->create(['is_personal' => true])->id;
    $principal = Principal::factory()->create(['organisation_id' => $organisationId]);
    $key = ApiKey::factory()->create(['owner_principal_id' => $principal->id]);
    $instant = '2040-01-02 03:04:05';
    $sourceId = storeConnectorSource($organisationId, 'native', [
        'access_mode' => 'managed',
        'selection_key' => hash('sha256', 'native'),
    ]);
    $batchId = storeConnectorRow('proposal_batches', [
        'organisation_id' => $organisationId,
        'source_id' => $sourceId,
        'proposed_by_principal_id' => $principal->id,
        'api_key_id' => $key->id,
        'request_id' => Str::uuid()->toString(),
        'status' => 'accepted',
        'submitted_at' => $instant,
        'expires_at' => $instant,
    ]);
    $path = 'inbox/Upload.md';
    $extractedText = '# Extracted heading';
    $proposalId = storeConnectorRow('proposals', [
        'organisation_id' => $organisationId,
        'source_id' => $sourceId,
        'scope_type' => 'organisation',
        'scope_id' => $organisationId,
        'batch_id' => $batchId,
        'operation_id' => Str::uuid()->toString(),
        'operation_digest' => hash_hmac('sha256', $path, 'fixture'),
        'status' => 'accepted',
        'materialisation_status' => 'applied',
        'publication_method' => 'direct',
        'client_kind' => 'api_key',
        'decided_at' => $instant,
        'action' => 'create',
        'stable_key' => $path,
        'title' => 'Upload',
        'path' => $path,
        'area' => 'inbox',
        'body' => $extractedText,
        'proposed_by_principal_id' => $principal->id,
        'api_key_id' => $key->id,
    ]);
    $item = Item::factory()->create([
        'source_id' => $sourceId, 'organisation_id' => $organisationId, 'path' => $path,
        'native_text_hash' => hash('sha256', $extractedText), 'revision_generation' => 1,
    ]);
    $channelId = storeConnectorRow('connector_channels', [
        'organisation_id' => $organisationId,
        'source_id' => $sourceId,
        'provider' => 'native',
        'kind' => 'managed_upload',
        'state' => 'active',
        'route_key' => hash('sha256', 'upload route'),
        'dedupe_namespace' => hash('sha256', 'upload namespace'),
    ]);
    $deliveryId = storeConnectorRow('connector_deliveries', [
        'channel_id' => $channelId,
        'dedupe_namespace' => hash('sha256', 'upload namespace'),
        'delivery_key' => hash('sha256', 'fixture-upload'),
        'state' => 'processed',
        'received_at' => $instant,
        'processed_at' => $instant,
        'purge_after' => $instant,
    ]);
    $recordId = storeConnectorRecord($organisationId, $sourceId, $item->id, [
        'item_id' => $item->id,
        'location_key' => hash('sha256', $path),
        'metadata' => json_encode(['schema_version' => 1, 'media_type' => 'application/pdf'], JSON_THROW_ON_ERROR),
    ]);
    $firstRevisionId = storeConnectorRevision($organisationId, $sourceId, $item->id, [
        'path' => $path, 'proposal_id' => $proposalId, 'native_action' => 'create',
        'native_markdown' => $extractedText, 'revision_generation' => 1,
    ]);
    DB::table('proposals')->where('id', $proposalId)->update(['item_revision_id' => $firstRevisionId]);
    storeConnectorRow('source_revision_records', [
        'organisation_id' => $organisationId, 'source_id' => $sourceId,
        'record_id' => $recordId, 'revision_id' => $firstRevisionId,
    ]);
    $item->delete();
    $tombstoneId = storeConnectorRevision($organisationId, $sourceId, $item->id, [
        'path' => $path, 'native_action' => 'delete', 'revision_generation' => 2,
    ]);
    $restoreId = storeConnectorRevision($organisationId, $sourceId, $item->id, [
        'path' => $path, 'native_action' => 'restore', 'revision_generation' => 3,
        'restored_from_revision_id' => $firstRevisionId, 'native_markdown' => $extractedText,
    ]);
    $revisions = DB::table('item_revisions')->where('item_id', $item->id)->orderBy('revision_generation')->get();

    expect($revisions->pluck('id')->all())->toBe([$firstRevisionId, $tombstoneId, $restoreId])
        ->and($revisions->pluck('native_markdown')->all())->toBe([$extractedText, null, $extractedText])
        ->and($revisions->last()->restored_from_revision_id)->toBe($firstRevisionId)
        ->and(DB::table('source_external_records')->where('id', $recordId)->value('item_id'))->toBe($item->id)
        ->and(DB::table('connector_deliveries')->where('id', $deliveryId)->value('scratch_ref_ciphertext'))->toBeNull()
        ->and(DB::table('items')->where('id', $item->id)->exists())->toBeFalse();
});

it('rejects invalid connector owners and cross-tenant references at the database boundary', function (): void {
    $organisationId = Organisation::factory()->create()->id;
    $otherOrganisationId = Organisation::factory()->create()->id;
    $connectionId = storeConnectorConnection($organisationId, 'drive', 'www.googleapis.com');
    $sourceId = storeConnectorSource($organisationId, 'drive', ['connection_id' => $connectionId]);
    $wrongTenantSource = storeConnectorSource($otherOrganisationId, 'drive');
    $cursor = [
        'organisation_id' => $organisationId,
        'stream_key' => hash('sha256', 'fixture stream'),
        'cursor_kind' => 'drive_changes',
        'run_phase' => 'catch_up',
    ];
    $channel = [
        'provider' => 'drive',
        'kind' => 'watch',
        'state' => 'active',
        'route_key' => hash('sha256', 'fixture route'),
        'dedupe_namespace' => hash('sha256', 'fixture namespace'),
    ];

    foreach ([
        ['source_sync_cursors', $cursor],
        ['source_sync_cursors', [...$cursor, 'source_id' => $sourceId, 'connection_id' => $connectionId]],
        ['source_sync_cursors', [...$cursor, 'source_id' => $wrongTenantSource]],
        ['connector_channels', [...$channel, 'organisation_id' => $organisationId]],
        ['connector_channels', [...$channel, 'source_id' => $sourceId]],
        ['connector_channels', [...$channel, 'organisation_id' => $organisationId, 'source_id' => $sourceId, 'connection_id' => $connectionId]],
        ['connector_channels', [...$channel, 'organisation_id' => $organisationId, 'source_id' => $wrongTenantSource]],
    ] as [$table, $attributes]) {
        expect(fn () => DB::transaction(fn () => storeConnectorRow($table, $attributes)))->toThrow(QueryException::class);
    }

    expect(fn () => DB::transaction(fn () => storeConnectorSource($otherOrganisationId, 'drive', ['connection_id' => $connectionId])))
        ->toThrow(QueryException::class);

    storeConnectorRow('source_sync_cursors', [...$cursor, 'source_id' => $sourceId]);
    storeConnectorRow('source_sync_cursors', [...$cursor, 'connection_id' => $connectionId]);
    storeConnectorRow('connector_channels', [...$channel, 'organisation_id' => $organisationId, 'source_id' => $sourceId]);

    expect(fn () => DB::transaction(fn () => DB::table('sources')->where('id', $sourceId)->delete()))
        ->toThrow(QueryException::class);
});

it('enforces nullable scope uniqueness and compares opaque paths and areas exactly', function (): void {
    $organisationId = Organisation::factory()->create()->id;
    $company = Company::factory()->create(['organisation_id' => $organisationId]);
    $product = Product::factory()->for($company)->create();
    $selection = ['selection_key' => hash('sha256', 'native'), 'access_mode' => 'managed'];
    $organisationSourceId = storeConnectorSource($organisationId, 'native', $selection);
    storeConnectorSource($organisationId, 'native', [...$selection, 'company_id' => $company->id, 'product_id' => $product->id]);

    expect(fn () => DB::transaction(fn () => storeConnectorSource($organisationId, 'native', $selection)))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => $company->delete()))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => storeConnectorRow('native_review_areas', [
            'organisation_id' => $organisationId, 'product_id' => $product->id, 'area' => 'notes',
        ])))->toThrow(QueryException::class);

    foreach (['résumé', 'Résumé', 'Resume'] as $area) {
        storeConnectorRow('native_review_areas', ['organisation_id' => $organisationId, 'area' => $area]);
        Item::factory()->create([
            'organisation_id' => $organisationId, 'source_id' => $organisationSourceId,
            'path' => $area.'.md', 'stable_key' => $area,
        ]);
    }

    expect(fn () => DB::transaction(fn () => storeConnectorRow('native_review_areas', ['organisation_id' => $organisationId, 'area' => 'résumé'])))
        ->toThrow(QueryException::class)
        ->and(DB::table('items')->where('source_id', $organisationSourceId)->count())->toBe(3);
});

it('stores a shared Drive feed, ACL snapshot and erasure marker independently of a source', function (): void {
    $organisationId = Organisation::factory()->create()->id;
    $principal = Principal::factory()->create(['organisation_id' => $organisationId]);
    $connectionId = storeConnectorConnection($organisationId, 'drive', 'www.googleapis.com');
    $cursorId = storeConnectorRow('source_sync_cursors', [
        'organisation_id' => $organisationId,
        'connection_id' => $connectionId,
        'stream_key' => hash('sha256', 'shared-drive-history'),
        'cursor_kind' => 'drive_changes',
        'run_phase' => 'catch_up',
        'feed_sequence' => 14,
    ]);
    $firstSourceId = storeConnectorSource($organisationId, 'drive', [
        'connection_id' => $connectionId,
        'selection_key' => hash('sha256', 'FolderA'),
        'acl_mode' => 'mirror',
    ]);
    $secondSourceId = storeConnectorSource($organisationId, 'drive', [
        'connection_id' => $connectionId,
        'selection_key' => hash('sha256', 'FolderB'),
    ]);

    foreach ([$firstSourceId => 12, $secondSourceId => 14] as $sourceId => $sequence) {
        storeConnectorRow('source_cursor_bindings', [
            'organisation_id' => $organisationId, 'source_id' => $sourceId, 'cursor_id' => $cursorId,
            'applied_sequence' => $sequence, 'state' => 'active',
        ]);
    }

    $recordId = storeConnectorRecord($organisationId, $firstSourceId, 'FileA', [
        'acl_version' => 2, 'acl_state' => 'verified', 'access_valid_until' => '2040-01-03 03:04:05',
    ]);
    $subjectKey = hash_hmac('sha256', 'fixture-group', 'provider-fixture-key');
    $subjectDigest = hash_hmac('sha256', 'fixture@example.test', 'erasure-fixture-key');

    storeConnectorRow('source_external_record_acl', [
        'organisation_id' => $organisationId, 'source_id' => $firstSourceId, 'record_id' => $recordId,
        'acl_version' => 2, 'subject_kind' => 'group', 'subject_key' => $subjectKey, 'role' => 'reader', 'effect' => 'allow',
    ]);
    storeConnectorRow('connector_principal_mappings', [
        'organisation_id' => $organisationId, 'connection_id' => $connectionId, 'subject_kind' => 'group',
        'subject_key' => $subjectKey, 'principal_id' => $principal->id, 'state' => 'verified',
    ]);
    storeConnectorRow('source_record_subjects', [
        'organisation_id' => $organisationId, 'source_id' => $firstSourceId, 'record_id' => $recordId,
        'subject_kind' => 'participant', 'subject_digest' => $subjectDigest,
    ]);
    $suppressionId = storeConnectorRow('erasure_suppressions', [
        'organisation_id' => $organisationId, 'provider' => 'any', 'authority_key' => hash('sha256', ''),
        'suppression_kind' => 'subject', 'subject_or_record_digest' => $subjectDigest,
    ]);

    expect(DB::table('source_cursor_bindings')->where('cursor_id', $cursorId)->orderBy('applied_sequence')->pluck('applied_sequence')->map(intval(...))->all())
        ->toBe([12, 14])
        ->and(DB::table('source_external_record_acl')->where('record_id', $recordId)->value('subject_key'))->toBe($subjectKey)
        ->and(DB::table('connector_principal_mappings')->where('subject_key', $subjectKey)->value('principal_id'))->toBe($principal->id)
        ->and(DB::table('source_record_subjects')->where('subject_digest', $subjectDigest)->value('record_id'))->toBe($recordId);

    DB::table('sources')->where('id', $firstSourceId)->delete();

    expect(DB::table('source_record_subjects')->where('record_id', $recordId)->exists())->toBeFalse()
        ->and(DB::table('erasure_suppressions')->where('id', $suppressionId)->exists())->toBeTrue();
});

it('fans out one GitHub App installation receipt across organisations and deduplicates instance routes', function (): void {
    $authority = 'github.com';
    $instant = '2040-01-02 03:04:05';
    $appId = storeConnectorRow('provider_apps', [
        'provider' => 'github_app',
        'authority' => $authority,
        'authority_key' => hash('sha256', $authority),
        'app_key' => hash('sha256', 'fixture-app-id'),
        'registration_settings' => json_encode(['schema_version' => 1, 'app_id' => 29], JSON_THROW_ON_ERROR),
        'ingress_settings' => json_encode(['schema_version' => 1, 'transport' => 'github_app'], JSON_THROW_ON_ERROR),
        'state' => 'active',
    ]);
    $channel = [
        'provider_app_id' => $appId,
        'provider' => 'github_app',
        'kind' => 'app_webhook',
        'state' => 'active',
        'route_key' => hash('sha256', 'fixture-instance-route'),
        'dedupe_namespace' => hash('sha256', 'fixture-instance-namespace'),
    ];
    $channelId = storeConnectorRow('connector_channels', $channel);

    expect(fn () => DB::transaction(fn () => storeConnectorRow('connector_channels', $channel)))->toThrow(QueryException::class);

    $deliveryId = storeConnectorRow('connector_deliveries', [
        'channel_id' => $channelId,
        'dedupe_namespace' => $channel['dedupe_namespace'],
        'delivery_key' => hash('sha256', 'fixture-github-delivery-id'),
        'state' => 'verified',
        'received_at' => $instant,
        'purge_after' => '2040-01-03 03:04:05',
    ]);

    foreach (['applied', 'retry'] as $state) {
        $organisationId = Organisation::factory()->create()->id;
        $connectionId = storeConnectorConnection($organisationId, 'github_app', $authority, [
            'provider_app_id' => $appId, 'auth_kind' => 'installation',
        ]);
        $sourceId = storeConnectorSource($organisationId, 'github_app', ['connection_id' => $connectionId]);
        storeConnectorRow('connector_sync_work', [
            'organisation_id' => $organisationId, 'source_id' => $sourceId, 'delivery_id' => $deliveryId,
            'work_key' => hash('sha256', 'fixture-github-delivery-id'),
            'kind' => 'receipt', 'state' => $state, 'next_attempt_at' => $instant,
        ]);
    }

    expect(DB::table('connector_sync_work')->where('delivery_id', $deliveryId)->pluck('state')->all())
        ->toEqualCanonicalizing(['applied', 'retry']);
});
