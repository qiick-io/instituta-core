<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Exceptions\McpDatabaseBudgetExhaustedException;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\VaultVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Mcp\Enums\ProtocolVersion;

/**
 * A review chunk holds the organisation row for update. Every row a context call writes references
 * that row by foreign key, so each insert waits for MCP's two-second lock limit and fails.
 */
it('exhausts the MCP budget of a normal context call while another transaction holds the organisation', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This reproduces a MySQL lock wait.');
    }

    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false, 'database.connections.organisation_holder' => config('database.connections.mysql')]);
    $organisation = Organisation::factory()->create();
    $company = Company::factory()->for($organisation)->create();
    $product = Product::factory()->for($company)->create();
    VaultVersion::factory()->for($organisation)->create(['sequence' => 1]);
    $principal = Principal::factory()->for($organisation)->create();
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Company, 'scope_id' => $company->id,
        'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Restricted]);
    $plain = app(CreateApiKeyAction::class)->execute($principal, 'agent', ScopeTypeEnum::Company, $company->id, RoleEnum::Owner,
        VisibilityEnum::Restricted, expiresAt: now()->addDay())['plain'];
    $call = fn () => $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'instituta_context', 'arguments' => [
        'q' => 'database budget for migrations', 'product_id' => $product->id, 'activity_type' => 'coding',
    ]]], ['Authorization' => 'Bearer '.$plain, 'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0]]);

    Exceptions::fake();
    $holder = DB::connection('organisation_holder');
    $holder->beginTransaction();
    try {
        $holder->table('organisations')->where('id', $organisation->id)->lockForUpdate()->first();
        $started = hrtime(true);
        $response = $call();
        $elapsedSeconds = (hrtime(true) - $started) / 1e9;
    } finally {
        $holder->rollBack();
        $holder->disconnect();
    }

    // The read succeeds, but its audit and session writes wait on the organisation row, so the agent gets an error.
    $response->assertOk()->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', '[database_timeout] The MCP database time limit was reached. Narrow the request or try again later. Retry after 5 s.');
    expect($elapsedSeconds)->toBeGreaterThan(2.0);
    Exceptions::assertReported(fn (McpDatabaseBudgetExhaustedException $exhaustion): bool => $exhaustion->context()['mcp_tool'] === 'instituta_context'
        && $exhaustion->context()['statement_timeouts'] >= 1);

    // Without the competing lock the same call keeps its session and reports nothing.
    Exceptions::fake();
    expect($call()->assertOk()->json('result.structuredContent.session'))->toBeString();
    Exceptions::assertNotReported(McpDatabaseBudgetExhaustedException::class);
});
