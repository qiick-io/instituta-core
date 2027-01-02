<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Exceptions\VaultReadRetryException;
use App\Models\Company;
use App\Models\ContractCall;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Inertia\Testing\AssertableInertia;

it('restarts an interrupted vault read on a new MySQL connection', function (bool $isMcp, bool $shouldTimeoutOnRetry = false): void {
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
    $freezeReadConnectionIds = [];
    $retryLimits = null;
    $connection->beforeExecuting(static function (string $sql, array $bindings) use ($connection, $interrupt, $isMcp, $shouldTimeoutOnRetry, &$freezeReadConnectionIds, &$retryLimits): void {
        if ($connection->transactionLevel() !== 1 || ! str_starts_with($sql, 'select * from `context_freezes`')) {
            return;
        }

        $pdo = $connection->getPdo();
        $freezeReadConnectionIds[] = (int) $pdo->query('select connection_id()')->fetchColumn();
        $freezeReadCount = count($freezeReadConnectionIds);
        if ($freezeReadCount === 1) {
            $interrupt->unprepared('KILL CONNECTION '.$freezeReadConnectionIds[0]);

            if ($shouldTimeoutOnRetry) {
                $disconnect = new PDOException('Lost connection to MySQL server during query');
                $disconnect->errorInfo = ['HY000', 2013, $disconnect->getMessage()];

                throw new QueryException($connection->getName(), $sql, $bindings, $disconnect);
            }
        } elseif ($isMcp && $freezeReadCount === 2) {
            $retryLimits = $pdo->query('select @@session.max_execution_time, @@session.innodb_lock_wait_timeout, @@session.lock_wait_timeout')->fetch(PDO::FETCH_NUM);

            if ($shouldTimeoutOnRetry) {
                $timeout = new PDOException('Statement timeout');
                $timeout->errorInfo = ['HY000', 3024, 'Statement timeout'];

                throw $timeout;
            }
        }
    });

    try {
        if ($isMcp) {
            if ($shouldTimeoutOnRetry) {
                Exceptions::fake();
            }

            $response = $this->postJson('/mcp', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => 'instituta_context', 'arguments' => ['q' => 'policy', 'product_id' => $product->id]],
            ], ['Authorization' => 'Bearer '.$credential['plain'], 'Accept' => 'application/json, text/event-stream'])
                ->assertOk();

            expect($retryLimits)->toBe([8000, 2, 2]);
            if ($shouldTimeoutOnRetry) {
                $response->assertJsonPath('result.isError', true)
                    ->assertJsonPath('result.content.0.text', '[database_timeout] The MCP database time limit was reached. Narrow the request or try again later. Retry after 5 s.');
                Exceptions::assertReported(static function (VaultReadRetryException $exception): bool {
                    $original = $exception->getPrevious();

                    return ($exception->errorInfo[1] ?? null) === 3024
                        && $original instanceof QueryException
                        && ($original->errorInfo[1] ?? null) === 2013
                        && str_starts_with($original->getSql(), 'select * from `context_freezes`');
                });
            } else {
                $response->assertJsonPath('result.isError', false)
                    ->assertJsonPath('result.structuredContent.lessons', [])
                    ->assertJsonPath('result.structuredContent.lessons_reason', 'no_snapshot');
                expect(ContractCall::query()->where('tool_or_endpoint', 'instituta_context')->count())->toBe(1);
            }
        } else {
            $this->actingAs($user)->get(route('resolved', ['product' => $product->id]))
                ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->component('brain/resolved')->where('product_id', $product->id));
        }

        $shouldReadLessons = $isMcp && ! $shouldTimeoutOnRetry;
        expect($freezeReadConnectionIds)->toHaveCount($shouldReadLessons ? 3 : 2)
            ->and($freezeReadConnectionIds[1])->not->toBe($freezeReadConnectionIds[0]);

        if ($shouldReadLessons) {
            // Lesson recall starts its own snapshot read on the recovered connection.
            expect($freezeReadConnectionIds[2])->toBe($freezeReadConnectionIds[1]);
        }
    } finally {
        DB::purge('vault_read_interrupt');
    }
})->with([
    'MCP context' => [true],
    'MCP context with a statement timeout on retry' => [true, true],
    'resolved web view' => [false],
]);
