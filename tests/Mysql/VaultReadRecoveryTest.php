<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Company;
use App\Models\ContractCall;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

it('restarts an interrupted vault read on a new MySQL connection', function (bool $isMcp): void {
    $connection = DB::connection();
    if ($connection->getDriverName() !== 'mysql') {
        $this->markTestSkipped('MySQL provides the connection ID and disconnect error used here.');
    }

    $this->withoutVite();
    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false]);
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $company = Company::factory()->for($organisation)->create();
    $product = Product::factory()->for($company)->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($user, $organisation, RoleEnum::Owner);
    $credential = app(CreateApiKeyAction::class)->execute(
        principal: $principal, name: 'vault read', scopeType: ScopeTypeEnum::Organisation,
        scopeId: $organisation->id, role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Restricted, expiresAt: now()->addDay(),
    );

    config(['database.connections.vault_read_interrupt' => $connection->getConfig()]);
    $interrupt = DB::connection('vault_read_interrupt');
    $connectionIds = [];
    $connection->beforeExecuting(static function (string $sql) use ($connection, $interrupt, &$connectionIds): void {
        if ($connection->transactionLevel() !== 1 || ! str_starts_with($sql, 'select * from `context_freezes`')) {
            return;
        }

        $connectionIds[] = (int) $connection->getPdo()->query('select connection_id()')->fetchColumn();
        if (count($connectionIds) === 1) {
            $interrupt->unprepared('KILL CONNECTION '.$connectionIds[0]);
        }
    });

    try {
        if ($isMcp) {
            $this->postJson('/mcp', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => 'instituta_context', 'arguments' => ['q' => 'policy', 'product_id' => $product->id]],
            ], ['Authorization' => 'Bearer '.$credential['plain'], 'Accept' => 'application/json, text/event-stream'])
                ->assertOk()->assertJsonPath('result.isError', false);

            expect(ContractCall::query()->where('tool_or_endpoint', 'instituta_context')->count())->toBe(1);
        } else {
            $this->actingAs($user)->get(route('resolved', ['product' => $product->id]))
                ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->component('brain/resolved')->where('product_id', $product->id));
        }

        expect($connectionIds)->toHaveCount(2)->and($connectionIds[0])->not->toBe($connectionIds[1]);
    } finally {
        DB::purge('vault_read_interrupt');
    }
})->with(['MCP context' => true, 'resolved web view' => false]);
