<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\RollUpBrainUsageAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ContractCall;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

it('audits concurrent reads while the InnoDB usage rollup locks and updates existing calls', function (bool $shouldReadExactItem): void {
    $driver = DB::getDriverName();
    if (! in_array($driver, ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Exercises concurrent InnoDB sessions.');
    }
    if ($driver === 'mariadb' && ! $shouldReadExactItem) {
        $this->markTestSkipped('MariaDB supports exact item reads and has no context search driver.');
    }

    useSharedLockStore();
    config(['instituta.mcp.enabled' => true]);
    $organisation = Organisation::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(), $organisation, RoleEnum::Owner);
    $key = app(CreateApiKeyAction::class)->execute(
        principal: $principal, name: 'Audit fixture', scopeType: ScopeTypeEnum::Organisation, scopeId: $organisation->id,
        role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Internal, scopes: [ApiKeyScopeEnum::BrainRead->value],
    )['plain'];
    // Let the rollup select the entire pending batch. With no index hint, MySQL can scan the whole table.
    $batchSize = 25;
    ContractCall::factory()->count($batchSize)->create([
        'organisation_id' => $organisation->id, 'scope_id' => $organisation->id, 'principal_id' => $principal->id,
        'tool_or_endpoint' => 'instituta_context',
    ]);

    // MariaDB supports exact item reads. The MySQL case continues to exercise context.
    $item = $shouldReadExactItem ? Item::factory()->for(Source::factory()->create(['organisation_id' => $organisation->id]))
        ->create(['organisation_id' => $organisation->id]) : null;
    $tool = $item === null ? ['name' => 'instituta_context', 'arguments' => ['q' => 'audit rollup']]
        : ['name' => 'instituta_read', 'arguments' => ['id' => $item->id]];

    $rollupConnection = DB::connection();
    $isolationVariable = $driver === 'mariadb' ? 'tx_isolation' : 'transaction_isolation';
    $sessionIsolation = $rollupConnection->scalar('select @@session.'.$isolationVariable);
    config(['database.connections.concurrent_audit_read' => [...$rollupConnection->getConfig(), 'name' => 'concurrent_audit_read']]);
    DB::connection('concurrent_audit_read')->statement('SET SESSION innodb_lock_wait_timeout = 1');
    $concurrentCalls = 0;
    $auditTable = $rollupConnection->getQueryGrammar()->wrapTable('contract_calls');
    DB::listen(function (QueryExecuted $query) use ($rollupConnection, $key, $tool, $item, $auditTable, &$concurrentCalls): void {
        if ($query->connection !== $rollupConnection || $rollupConnection->transactionLevel() === 0 || ! str_contains($query->sql, $auditTable)
            || ! str_contains($query->sql, ' in (')
            || (! str_ends_with($query->sql, 'for update') && ! str_starts_with($query->sql, 'update '))) {
            return;
        }

        // A missing UUID beyond the batch locks the end gap under REPEATABLE READ,
        // even with a primary-key lookup. Emulate a candidate disappearing before it is locked.
        $rollupConnection->table('contract_calls')->where('id', 'ffffffff-ffff-4fff-8fff-ffffffffffff')->lockForUpdate()->first(['id']);

        DB::setDefaultConnection('concurrent_audit_read');

        try {
            $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => ++$concurrentCalls, 'method' => 'tools/call', 'params' => $tool],
                ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$key])
                ->assertOk()->assertJsonPath('result.isError', false);
            if ($item !== null) {
                $response->assertJsonPath('result.structuredContent.item.id', $item->id);
            }
        } finally {
            DB::setDefaultConnection($rollupConnection->getName());
        }
    });

    try {
        $rollup = app(RollUpBrainUsageAction::class);
        expect($rollup->execute())->toBe($batchSize)
            ->and($concurrentCalls)->toBe(2)
            ->and(ContractCall::query()->whereNull('rolled_up_at')->count())->toBe(2)
            ->and($rollupConnection->scalar('select @@session.'.$isolationVariable))->toBe($sessionIsolation);
    } finally {
        DB::purge('concurrent_audit_read');
    }

    $this->artisan('audit:verify')->assertSuccessful();
})->with([
    'context search' => [false],
    'exact item read' => [true],
]);
