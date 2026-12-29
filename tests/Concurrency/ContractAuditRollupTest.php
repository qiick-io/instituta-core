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
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

it('audits context while the MySQL usage rollup locks and updates existing calls', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Exercises concurrent InnoDB sessions.');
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

    $rollupConnection = DB::connection();
    config(['database.connections.concurrent_context' => [...$rollupConnection->getConfig(), 'name' => 'concurrent_context']]);
    DB::connection('concurrent_context')->statement('SET SESSION innodb_lock_wait_timeout = 1');
    $concurrentCalls = 0;
    DB::listen(function (QueryExecuted $query) use ($rollupConnection, $key, &$concurrentCalls): void {
        if ($query->connection !== $rollupConnection || $rollupConnection->transactionLevel() === 0 || ! str_contains($query->sql, '`contract_calls`')
            || (! str_ends_with($query->sql, 'for update') && ! str_starts_with($query->sql, 'update '))) {
            return;
        }

        // While maintenance still holds its locks, the real MCP route uses a second MySQL session.
        DB::setDefaultConnection('concurrent_context');

        try {
            $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => ++$concurrentCalls, 'method' => 'tools/call', 'params' => [
                'name' => 'instituta_context', 'arguments' => ['q' => 'audit rollup'],
            ]], ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$key])
                ->assertOk()->assertJsonPath('result.isError', false);
        } finally {
            DB::setDefaultConnection($rollupConnection->getName());
        }
    });

    try {
        $rollup = app(RollUpBrainUsageAction::class);
        expect($rollup->execute())->toBe($batchSize)
            ->and($concurrentCalls)->toBe(2)
            ->and(ContractCall::query()->whereNull('rolled_up_at')->count())->toBe(2);
    } finally {
        DB::purge('concurrent_context');
    }

    $this->artisan('audit:verify')->assertSuccessful();
});
