<?php

declare(strict_types=1);

use App\Actions\ForgetIdempotencyKeysAction;
use App\Actions\RemoveSourceAction;
use App\Actions\RevokeApiKeyAction;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemLink;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ConnectorSchemaGuardService;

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

it('resumes an interrupted page and publishes its records once using the frozen schema', function (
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
    $schemaGuard = new ConnectorSchemaGuardService;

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
            'feed_sequence' => 1,
            'next_fetch_at' => $instant,
        ]);
        $bindingId = storeConnectorRow('source_cursor_bindings', [
            'organisation_id' => $organisationId,
            'source_id' => $sourceId,
            'cursor_id' => $cursorId,
            'joined_sequence' => 1,
            'applied_sequence' => 1,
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
            'state' => 'queued',
            'hint_ciphertext' => Crypt::encryptString($externalId),
            'next_attempt_at' => $instant,
        ]);

        $cursorQuery = DB::table('source_sync_cursors')->where('id', $cursorId);
        $workQuery = DB::table('connector_sync_work')->where('id', $workId);
        $bindingQuery = DB::table('source_cursor_bindings')->where('id', $bindingId);
        $recordAttributes = ['metadata' => json_encode(['schema_version' => 1, ...$provenance], JSON_THROW_ON_ERROR)];
        expect(fn () => DB::transaction(function () use ($organisationId, $sourceId, $externalId, $recordAttributes, $cursorQuery, $workQuery): void {
            storeConnectorRecord($organisationId, $sourceId, $externalId, $recordAttributes);
            $cursorQuery->update(['continuation_ciphertext' => null, 'feed_sequence' => 2]);
            $workQuery->update(['state' => 'applied']);

            throw new RuntimeException('Fixture interruption');
        }))->toThrow(RuntimeException::class, 'Fixture interruption');

        $cursor = (clone $cursorQuery)->firstOrFail();
        expect(json_decode(Crypt::decryptString($cursor->continuation_ciphertext), true, flags: JSON_THROW_ON_ERROR))->toBe($resumePosition)
            ->and((int) $cursor->feed_sequence)->toBe(1)
            ->and($workQuery->value('state'))->toBe('queued')
            ->and((int) $bindingQuery->value('applied_sequence'))->toBe(1);

        $revisionId = DB::transaction(function () use ($organisationId, $sourceId, $externalId, $recordAttributes, $cursorQuery, $workQuery, $bindingQuery): string {
            $item = Item::factory()->create(['source_id' => $sourceId, 'organisation_id' => $organisationId]);
            $recordId = storeConnectorRecord($organisationId, $sourceId, $externalId, [
                'item_id' => $item->id,
                ...$recordAttributes,
            ]);
            $revisionId = storeConnectorRevision($organisationId, $sourceId, $item->id);
            storeConnectorRow('source_revision_records', [
                'organisation_id' => $organisationId,
                'source_id' => $sourceId,
                'record_id' => $recordId,
                'revision_id' => $revisionId,
            ]);
            $cursorQuery->update(['continuation_ciphertext' => null, 'feed_sequence' => 2, 'write_version' => 1]);
            $workQuery->update(['state' => 'applied', 'hint_ciphertext' => null]);
            $bindingQuery->update(['applied_sequence' => 2]);

            return $revisionId;
        });
        expect((clone $cursorQuery)->where('write_version', 0)->update(['feed_sequence' => 99]))->toBe(0);
        expect(fn () => DB::transaction(fn () => storeConnectorRecord($organisationId, $sourceId, $externalId, $recordAttributes)))
            ->toThrow(QueryException::class);

        $revisionRecord = DB::table('source_revision_records')
            ->join('source_external_records', 'source_external_records.id', '=', 'source_revision_records.record_id')
            ->where('source_revision_records.revision_id', $revisionId)
            ->firstOrFail(['external_id_ciphertext', 'metadata']);
        $cursor = DB::table('source_sync_cursors')->where('id', $cursorId)->firstOrFail();

        expect(DB::table('sources')->where('id', $sourceId)->value('content_state'))->toBe('hidden')
            ->and($cursor->continuation_ciphertext)->toBeNull()
            ->and((int) $cursor->feed_sequence)->toBe(2)
            ->and((string) $cursor->next_fetch_at)->toBe($instant)
            ->and((int) DB::table('source_cursor_bindings')->where('id', $bindingId)->value('applied_sequence'))->toBe(2)
            ->and(DB::table('connector_sync_work')->where('id', $workId)->value('state'))->toBe('applied')
            ->and(Crypt::decryptString($revisionRecord->external_id_ciphertext))->toBe($externalId)
            ->and(json_decode($revisionRecord->metadata, true, flags: JSON_THROW_ON_ERROR))->toEqual(['schema_version' => 1, ...$provenance]);
    } finally {
        $schemaGuard->finish();
    }
})->with('connected provider records');

it('rebuilds an expired provider cursor without advancing its accepted checkpoint prematurely', function (
    string $provider, string $authority, array $checkpoint, array $error, array $replacement, array $completed,
): void {
    $organisationId = Organisation::factory()->create()->id;
    $connectionId = storeConnectorConnection($organisationId, $provider, $authority);
    $cursorId = storeConnectorRow('source_sync_cursors', [
        'organisation_id' => $organisationId,
        'connection_id' => $connectionId,
        'stream_key' => hash('sha256', $provider),
        'cursor_kind' => $provider,
        'run_phase' => 'catch_up',
        'checkpoint_ciphertext' => Crypt::encryptString(json_encode($checkpoint, JSON_THROW_ON_ERROR)),
        'continuation_ciphertext' => Crypt::encryptString('expired traversal'),
        'feed_sequence' => 8,
    ]);
    $cursor = DB::table('source_sync_cursors')->where('id', $cursorId);

    $cursor->update([
        'run_phase' => 'enumerating',
        'generation' => 1,
        'continuation_ciphertext' => Crypt::encryptString(json_encode($replacement, JSON_THROW_ON_ERROR)),
    ]);
    $pending = $cursor->firstOrFail();
    expect(json_decode(Crypt::decryptString($pending->checkpoint_ciphertext), true, flags: JSON_THROW_ON_ERROR))->toBe($checkpoint)
        ->and(json_decode(Crypt::decryptString($pending->continuation_ciphertext), true, flags: JSON_THROW_ON_ERROR))->toBe($replacement)
        ->and((int) $pending->feed_sequence)->toBe(8);

    $workId = storeConnectorRow('connector_sync_work', [
        'organisation_id' => $organisationId,
        'source_id' => storeConnectorSource($organisationId, $provider, ['connection_id' => $connectionId]),
        'cursor_id' => $cursorId,
        'work_key' => hash('sha256', $cursorId.':rebuild'),
        'kind' => 'rebuild',
        'state' => 'applied',
        'outcome_code' => (string) $error['status'],
        'next_attempt_at' => '2040-01-02 03:04:05',
    ]);
    expect((clone $cursor)->where('generation', 0)->update(['feed_sequence' => 9]))->toBe(0);
    expect((clone $cursor)->where('generation', 1)->update([
        'run_phase' => 'catch_up', 'feed_sequence' => 9, 'continuation_ciphertext' => null,
        'checkpoint_ciphertext' => Crypt::encryptString(json_encode($completed, JSON_THROW_ON_ERROR)),
    ]))->toBe(1);

    $this->assertDatabaseHas('source_sync_cursors', ['id' => $cursorId, 'generation' => 1, 'feed_sequence' => 9, 'continuation_ciphertext' => null]);
    $this->assertDatabaseHas('connector_sync_work', ['id' => $workId, 'cursor_id' => $cursorId, 'outcome_code' => (string) $error['status']]);
    expect(json_decode(Crypt::decryptString($cursor->value('checkpoint_ciphertext')), true, flags: JSON_THROW_ON_ERROR))->toBe($completed);
})->with([
    // https://developers.google.com/workspace/gmail/api/guides/sync
    'Gmail expired history' => ['gmail', 'gmail.googleapis.com', ['historyId' => '955100'],
        ['status' => 404], ['labelIds' => ['Label_2']], ['historyId' => '955213']],
    // https://dropbox.github.io/dropbox-api-v2-explorer/#files_list_folder_continue
    'Dropbox cursor reset' => ['dropbox', 'api.dropboxapi.com', ['cursor' => 'expired'],
        ['status' => 409, 'error' => ['.tag' => 'reset']], ['path' => 'ns:42/Handbook'], ['cursor' => 'replacement']],
    // https://learn.microsoft.com/en-us/graph/api/driveitem-delta
    'OneDrive delta reset' => ['onedrive', 'graph.microsoft.com', ['@odata.deltaLink' => 'https://graph.microsoft.com/v1.0/me/drive/root/delta?token=expired'],
        ['status' => 410, 'error' => ['code' => 'resyncChangesApplyDifferences']],
        ['Location' => 'https://graph.microsoft.com/v1.0/me/drive/root/delta?token=rebuild'],
        ['@odata.deltaLink' => 'https://graph.microsoft.com/v1.0/me/drive/root/delta?token=accepted']],
    // https://developers.asana.com/reference/events
    'Asana expired event token' => ['asana', 'app.asana.com', ['sync' => 'expired'],
        ['status' => 412, 'sync' => 'replacement'], ['resource' => '200', 'sync' => 'replacement'], ['sync' => 'caught-up']],
]);

it('withdraws a record from one provider selection without withdrawing it from another', function (
    string $provider, string $authority, array $firstSelection, array $secondSelection, string $externalId,
): void {
    $organisationId = Organisation::factory()->create()->id;
    $connectionId = storeConnectorConnection($organisationId, $provider, $authority);
    $recordIds = [];

    foreach ([$firstSelection, $secondSelection] as $selection) {
        $settings = json_encode(['schema_version' => 1, ...$selection], JSON_THROW_ON_ERROR);
        $sourceId = storeConnectorSource($organisationId, $provider, [
            'connection_id' => $connectionId, 'settings' => $settings, 'selection_key' => hash('sha256', $settings),
        ]);
        $recordIds[] = storeConnectorRecord($organisationId, $sourceId, $externalId);
    }

    DB::table('source_external_records')->where('id', $recordIds[0])->update([
        'state' => 'withdrawn', 'deleted_at' => '2040-01-02 03:04:05',
    ]);

    $this->assertDatabaseHas('source_external_records', ['id' => $recordIds[0], 'state' => 'withdrawn']);
    $this->assertDatabaseHas('source_external_records', ['id' => $recordIds[1], 'external_key' => hash('sha256', $externalId), 'state' => 'active']);
})->with([
    'Gmail labels' => ['gmail', 'gmail.googleapis.com', ['labelIds' => ['Label_2']], ['labelIds' => ['Label_3']], 'MessageA'],
    'Linear project move' => ['linear', 'api.linear.app', ['projectId' => 'ProjectA'], ['projectId' => 'ProjectB'], 'IssueA'],
    'Todoist project move' => ['todoist', 'api.todoist.com', ['project_id' => 'ProjectA'], ['project_id' => 'ProjectB'], 'TaskA'],
    'Asana project membership' => ['asana', 'app.asana.com', ['project_gid' => '200'], ['project_gid' => '201'], 'TaskA'],
]);

it('retains the independent continuation for a nested Notion block traversal', function (): void {
    $organisationId = Organisation::factory()->create()->id;
    $sourceId = storeConnectorSource($organisationId, 'notion');
    $pageId = storeConnectorRecord($organisationId, $sourceId, 'page-1');
    $blockId = storeConnectorRecord($organisationId, $sourceId, 'block-1', ['parent_record_id' => $pageId, 'record_kind' => 'block']);
    $outerContinuation = ['has_more' => true, 'next_cursor' => 'pages-2'];
    $nestedContinuation = ['has_more' => true, 'next_cursor' => 'children-2'];
    $cursorIds = [];

    foreach (['database' => $outerContinuation, 'block-1' => $nestedContinuation] as $stream => $position) {
        $cursorIds[$stream] = storeConnectorRow('source_sync_cursors', [
            'organisation_id' => $organisationId, 'source_id' => $sourceId,
            'stream_key' => hash('sha256', $stream), 'cursor_kind' => 'notion_query', 'run_phase' => 'catch_up',
            'continuation_ciphertext' => Crypt::encryptString(json_encode($position, JSON_THROW_ON_ERROR)),
        ]);
    }

    storeConnectorRecord($organisationId, $sourceId, 'block-2', ['parent_record_id' => $blockId, 'record_kind' => 'block']);
    DB::table('source_sync_cursors')->where('id', $cursorIds['block-1'])->update(['continuation_ciphertext' => null, 'feed_sequence' => 1]);

    $this->assertDatabaseHas('source_external_records', ['parent_record_id' => $blockId, 'external_key' => hash('sha256', 'block-2')]);
    $pending = DB::table('source_sync_cursors')->where('id', $cursorIds['database'])->value('continuation_ciphertext');
    expect(json_decode(Crypt::decryptString($pending), true, flags: JSON_THROW_ON_ERROR))->toBe($outerContinuation);
});

it('binds upstream MCP progress to a protected resource independently of its issuer', function (): void {
    $organisationId = Organisation::factory()->create()->id;
    $issuer = 'https://auth.example.test';
    $resource = 'https://mcp.example.test/brain';
    $otherResource = 'https://mcp.example.test/other';
    $resourceDigests = [];

    foreach ([$resource, $otherResource] as $audience) {
        $resourceDigests[$audience] = storeConnectorConnection($organisationId, 'mcp', $issuer, [
            'resource_key' => hash('sha256', $audience),
            'auth_options_ciphertext' => Crypt::encryptString(json_encode([
                'schema_version' => 1, 'resource' => $audience, 'authorization_servers' => [$issuer],
            ], JSON_THROW_ON_ERROR)),
            'refresh_token_ciphertext' => Crypt::encryptString('refresh for '.$audience),
        ]);
    }

    $connectionId = DB::table('source_connections')->where('organisation_id', $organisationId)
        ->where('authority_key', hash('sha256', $issuer))->where('resource_key', hash('sha256', $resource))
        ->soleValue('id');
    expect($connectionId)->toBe($resourceDigests[$resource]);

    DB::table('source_connections')->where('id', $connectionId)->update([
        'state' => 'revoked', 'refresh_token_ciphertext' => null, 'authorisation_version' => 1,
    ]);

    $this->assertDatabaseHas('source_connections', ['id' => $connectionId, 'state' => 'revoked', 'refresh_token_ciphertext' => null]);
    $this->assertDatabaseHas('source_connections', ['id' => $resourceDigests[$otherResource], 'state' => 'active', 'authorisation_version' => 0]);
});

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
        'state' => 'staged',
        'received_at' => $instant,
        'purge_after' => '2040-01-03 03:04:05',
        'scratch_ref_ciphertext' => Crypt::encryptString('transient MIME reference'),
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

    DB::table('connector_deliveries')->where('id', $deliveryId)->update([
        'state' => 'processed', 'processed_at' => $instant, 'scratch_ref_ciphertext' => null,
    ]);

    expect(DB::table('source_revision_records')->where('revision_id', $revisionId)->pluck('record_id')->all())->toEqualCanonicalizing([$messageId, $attachmentId])
        ->and(DB::table('source_external_records')->where('id', $attachmentId)->value('parent_record_id'))->toBe($messageId)
        ->and(DB::table('connector_deliveries')->where('id', $deliveryId)->value('scratch_ref_ciphertext'))->toBeNull();

    DB::table('connector_channels')->where('id', $channelId)->update(['state' => 'revoked', 'generation' => 1, 'revoked_at' => $instant]);
    expect(DB::table('connector_channels')->where('id', $channelId)->where('generation', 0)->where('state', 'active')->exists())->toBeFalse();

    app(RemoveSourceAction::class)->execute(Source::query()->findOrFail($sourceId));
    $this->assertDatabaseMissing('source_external_records', ['id' => $messageId]);
    $this->assertDatabaseMissing('connector_deliveries', ['id' => $deliveryId]);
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

it('restricts deleting or rebinding a source with tenant-qualified content and proposals', function (string $table): void {
    $organisationId = Organisation::factory()->create()->id;
    $otherOrganisationId = Organisation::factory()->create()->id;
    $sourceId = storeConnectorSource($organisationId, 'local');
    $otherSourceId = storeConnectorSource($otherOrganisationId, 'local');
    $principal = Principal::factory()->create(['organisation_id' => $organisationId]);
    $rowId = match ($table) {
        'items' => Item::factory()->create(['organisation_id' => $organisationId, 'source_id' => $sourceId])->id,
        'item_revisions' => storeConnectorRevision($organisationId, $sourceId, Str::uuid()->toString()),
        'proposals' => Proposal::factory()->create([
            'organisation_id' => $organisationId, 'source_id' => $sourceId, 'proposed_by_principal_id' => $principal->id,
        ])->id,
        'proposal_batches' => storeConnectorRow('proposal_batches', [
            'organisation_id' => $organisationId, 'source_id' => $sourceId, 'proposed_by_principal_id' => $principal->id,
            'request_id' => Str::uuid()->toString(), 'status' => 'accepted', 'expires_at' => '2040-01-02 03:04:05',
        ]),
    };

    expect(fn () => DB::transaction(fn () => DB::table($table)->where('id', $rowId)->update(['source_id' => $otherSourceId])))
        ->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('sources')->delete($sourceId)))
        ->toThrow(QueryException::class);
    $this->assertDatabaseHas($table, ['id' => $rowId, 'source_id' => $sourceId]);

    app(RemoveSourceAction::class)->execute(Source::query()->findOrFail($sourceId));

    if ($table === 'proposals') {
        $this->assertDatabaseHas($table, ['id' => $rowId, 'source_id' => null, 'status' => 'rejected']);
    } else {
        $this->assertDatabaseMissing($table, ['id' => $rowId]);
    }
    $this->assertDatabaseMissing('sources', ['id' => $sourceId]);
    $this->assertDatabaseHas('sources', ['id' => $otherSourceId]);
})->with(['items', 'item_revisions', 'proposals', 'proposal_batches']);

it('erases credential and principal attribution while retaining proposals and applied revisions', function (): void {
    $organisationId = Organisation::factory()->create()->id;
    $sourceId = storeConnectorSource($organisationId, 'local');
    $principal = Principal::factory()->create(['organisation_id' => $organisationId]);
    $key = ApiKey::factory()->create(['owner_principal_id' => $principal->id]);
    $batch = [
        'organisation_id' => $organisationId, 'source_id' => $sourceId, 'proposed_by_principal_id' => $principal->id,
        'api_key_id' => $key->id, 'expires_at' => '2040-01-02 03:04:05',
    ];
    $acceptedBatchId = storeConnectorRow('proposal_batches', [...$batch, 'request_id' => Str::uuid()->toString(), 'status' => 'accepted']);
    $draftBatchId = storeConnectorRow('proposal_batches', [...$batch, 'request_id' => Str::uuid()->toString(), 'status' => 'draft']);
    $foreignPrincipal = Principal::factory()->create();
    expect(fn () => DB::transaction(fn () => storeConnectorRow('proposal_batches', [
        ...$batch, 'request_id' => Str::uuid()->toString(), 'status' => 'draft', 'proposed_by_principal_id' => $foreignPrincipal->id,
    ])))->toThrow(QueryException::class);
    $unkeyedBatchId = storeConnectorRow('proposal_batches', [
        ...$batch, 'request_id' => Str::uuid()->toString(), 'status' => 'open', 'api_key_id' => null,
    ]);
    $otherKey = ApiKey::factory()->create(['owner_principal_id' => $principal->id]);
    $otherBatchId = storeConnectorRow('proposal_batches', [
        ...$batch, 'request_id' => Str::uuid()->toString(), 'status' => 'open', 'api_key_id' => $otherKey->id,
    ]);
    $proposal = Proposal::factory()->accepted()->create(['proposed_by_principal_id' => $principal->id, 'source_id' => $sourceId, 'api_key_id' => $key->id]);
    DB::table('proposals')->where('id', $proposal->id)->update(['batch_id' => $acceptedBatchId]);
    $revisionId = storeConnectorRevision($organisationId, $sourceId, Str::uuid()->toString(), ['proposal_id' => $proposal->id]);

    app(RevokeApiKeyAction::class)->execute($key);
    $this->assertDatabaseHas('proposal_batches', ['id' => $unkeyedBatchId, 'status' => 'expired', 'api_key_id' => null]);
    $this->assertDatabaseHas('proposal_batches', ['id' => $otherBatchId, 'status' => 'open']);
    DB::table('api_keys')->delete($otherKey->id);
    app(ForgetIdempotencyKeysAction::class)->expireBatches();
    $this->assertDatabaseHas('proposal_batches', ['id' => $otherBatchId, 'status' => 'expired', 'api_key_id' => null]);
    DB::table('api_keys')->delete($key->id);
    expect(fn () => DB::transaction(fn () => DB::table('principals')->delete($principal->id)))->toThrow(QueryException::class);
    DB::transaction(function () use ($principal): void {
        $forget = app(ForgetIdempotencyKeysAction::class);
        $forget->forgetBatchActors($forget->forPrincipals([$principal->id]));
        DB::table('principals')->delete($principal->id);
    });

    $this->assertDatabaseHas('proposal_batches', ['id' => $draftBatchId, 'status' => 'expired', 'api_key_id' => null, 'proposed_by_principal_id' => null]);
    $this->assertDatabaseHas('proposal_batches', ['id' => $unkeyedBatchId, 'status' => 'expired', 'api_key_id' => null, 'proposed_by_principal_id' => null]);
    $this->assertDatabaseHas('proposal_batches', ['id' => $acceptedBatchId, 'status' => 'accepted', 'api_key_id' => null, 'proposed_by_principal_id' => null]);
    $this->assertDatabaseHas('proposals', ['id' => $proposal->id, 'batch_id' => $acceptedBatchId, 'api_key_id' => null, 'proposed_by_principal_id' => null]);
    $this->assertDatabaseHas('item_revisions', ['id' => $revisionId, 'proposal_id' => $proposal->id]);
});

it('keeps the original organisation scope in a completed erasure request', function (): void {
    $organisationId = Organisation::factory()->create()->id;
    $requestId = storeConnectorRow('erasure_requests', [
        'organisation_id' => $organisationId, 'mode' => 'delete', 'status' => 'completed',
        'steps' => '{}', 'requested_at' => '2040-01-02 03:04:05', 'completed_at' => '2040-01-02 03:04:06',
    ]);

    DB::table('organisations')->delete($organisationId);

    $this->assertDatabaseHas('erasure_requests', ['id' => $requestId, 'organisation_id' => $organisationId, 'status' => 'completed']);
});

it('validates graph edge vocabulary in PHP while leaving the storage extensible', function (string $attribute): void {
    $link = ItemLink::factory()->create();

    expect(fn () => $link->update([$attribute => 'future_value']))->toThrow(InvalidArgumentException::class);
    expect(DB::table('item_links')->where('id', $link->id)->update([$attribute => 'future_value']))->toBe(1);
})->with(['relation', 'origin']);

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
    $sharedDriveCursorId = storeConnectorRow('source_sync_cursors', [
        'organisation_id' => $organisationId,
        'connection_id' => $connectionId,
        'stream_key' => hash('sha256', 'corpus:shared-drive-1'),
        'cursor_kind' => 'drive_changes',
        'run_phase' => 'catch_up',
        'feed_sequence' => 1,
    ]);
    $watch = [
        'organisation_id' => $organisationId, 'connection_id' => $connectionId, 'cursor_id' => $cursorId,
        'provider' => 'drive', 'kind' => 'watch', 'state' => 'active',
        'resource_key' => hash('sha256', 'watched resource'),
        'dedupe_namespace' => hash('sha256', 'consumer feed'),
    ];
    $oldChannel = storeConnectorRow('connector_channels', [...$watch,
        'route_key' => hash('sha256', 'old channel'), 'subscription_key' => hash('sha256', 'channel-1'),
        'expires_at' => '2040-01-03 03:04:05', 'generation' => 1,
    ]);
    $newChannel = storeConnectorRow('connector_channels', [...$watch,
        'route_key' => hash('sha256', 'replacement channel'), 'subscription_key' => hash('sha256', 'channel-2'),
        'expires_at' => '2040-01-04 03:04:05', 'generation' => 2,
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

    expect(DB::table('connector_channels')->where('cursor_id', $cursorId)->where('state', 'active')->count())->toBe(2);
    DB::table('connector_channels')->where('id', $oldChannel)->update(['state' => 'revoked', 'revoked_at' => '2040-01-03 03:04:05']);
    $this->assertDatabaseHas('connector_channels', ['id' => $newChannel, 'cursor_id' => $cursorId, 'state' => 'active']);
    $this->assertDatabaseHas('source_sync_cursors', ['id' => $sharedDriveCursorId, 'feed_sequence' => 1]);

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

    $pending = DB::table('connector_sync_work')->where('delivery_id', $deliveryId)->where('state', 'retry');
    expect($pending->update(['state' => 'applied', 'attempts' => 2, 'completed_at' => $instant]))->toBe(1);
    expect(DB::table('connector_sync_work')->where('delivery_id', $deliveryId)->where('state', 'applied')->count())->toBe(2);
    expect(DB::table('connector_sync_work')->where('delivery_id', $deliveryId)->where('attempts', 2)->count())->toBe(1);
});
