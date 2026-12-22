<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\QuotaMetricEnum;
use App\Models\AgentSession;
use App\Models\Company;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\QuotaUsage;
use App\Models\User;
use App\Models\VaultVersion;
use App\Services\AgentLessonService;
use App\Services\QuotaEnforcementService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;

it('serves parallel MCP reads, feedback and lessons on one credential with a quota', function (): void {
    if (DB::connection()->getDriverName() !== 'mysql' || ! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('Needs MySQL and the pcntl and posix extensions.');
    }

    config([
        'instituta.mcp.enabled' => true,
        'cache.default' => 'database',
        'ai.embeddings.enabled' => false,
        'app.key' => 'base64:'.base64_encode(random_bytes(32)),
    ]);
    Notification::fake();
    $organisation = Organisation::factory()->create();
    $company = Company::factory()->for($organisation)->create();
    $product = Product::factory()->for($company)->create();
    $owner = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $source = app(ProvisionNativeSourceAction::class)->execute($product, $owner);
    $item = Item::factory()->for($source)->create(['company_id' => $company->id, 'product_id' => $product->id]);
    VaultVersion::factory()->for($organisation)->create(['sequence' => 1]);
    app(SettingsContract::class)->set(
        [AgentLessonService::CAPTURE_ENABLED => true],
        ScopeRef::of('product', $product->id, $organisation->id),
    );
    $issued = app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'Parallel MCP agent',
        scopeType: ScopeTypeEnum::Product,
        scopeId: $product->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Internal,
        scopes: [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value],
        rateLimitPerMinute: 1000,
    );
    app(QuotaEnforcementService::class)->setLimit(ScopeTypeEnum::Organisation, $organisation->id, QuotaMetricEnum::ContractCalls, 1000);

    $calls = [
        ['instituta_context', ['q' => 'return policy'], 'session'],
        ['instituta_search', ['q' => 'return policy', 'mode' => 'keyword'], 'results'],
        ['instituta_read', ['id' => $item->id], 'item'],
        ['instituta_feedback', ['kind' => 'missing', 'summary' => 'Document return eligibility.'], 'status'],
        ['instituta_propose', [
            'kind' => 'lesson',
            'activity_type' => 'support',
            'outcome_kind' => 'mistake',
            'situation' => 'A return reply was drafted using the product help article.',
            'what_happened' => 'The draft omitted the eligibility condition.',
            'takeaway' => 'Check return eligibility before replying to a customer.',
            'scope' => ['product_id' => $product->id],
            'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'),
        ], 'status'],
    ];

    // Fork only after closing the fixture connection. Each worker drives the HTTP kernel on its own connection.
    DB::disconnect();
    $workers = [];
    $workerCount = 10;
    $requestsPerWorker = 50;

    try {
        for ($worker = 0; $worker < $workerCount; $worker++) {
            $channels = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($channels === false) {
                throw new RuntimeException('Could not open a worker channel.');
            }

            [$parentChannel, $workerChannel] = $channels;
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('Could not start an MCP worker.');
            }

            if ($pid === 0) {
                fclose($parentChannel);
                DB::reconnect();
                Exceptions::fake();
                $failure = '';

                try {
                    // Offset the sequence so both read and write tools are active throughout the run.
                    for ($request = 0; $request < $requestsPerWorker; $request++) {
                        [$tool, $arguments, $field] = $calls[($worker + $request) % count($calls)];
                        $this->postJson('/mcp', [
                            'jsonrpc' => '2.0',
                            'id' => $request,
                            'method' => 'tools/call',
                            'params' => ['name' => $tool, 'arguments' => $arguments],
                        ], [
                            'Accept' => 'application/json, text/event-stream',
                            'Authorization' => 'Bearer '.$issued['plain'],
                        ])->assertOk()
                            ->assertJsonPath('result.isError', false)
                            ->assertJsonStructure(['result' => ['structuredContent' => [$field]]]);
                    }
                } catch (Throwable $exception) {
                    $reported = Exceptions::reported()[0] ?? $exception;
                    $failure = "$tool: ".$exception->getMessage().' '.$reported->getMessage();
                }

                $deadlocks = collect(Exceptions::reported())->filter(fn (Throwable $exception): bool => $exception instanceof QueryException
                    && (($exception->errorInfo[0] ?? null) === '40001' || ($exception->errorInfo[1] ?? null) === 1213))->count();
                fwrite($workerChannel, json_encode(['failure' => $failure, 'deadlocks' => $deadlocks], JSON_THROW_ON_ERROR));
                fclose($workerChannel);
                exit(0);
            }

            fclose($workerChannel);
            stream_set_timeout($parentChannel, 45);
            $workers[$pid] = $parentChannel;
        }

        $results = [];
        foreach ($workers as $pid => $channel) {
            $results[] = stream_get_contents($channel);
            fclose($channel);
            if (pcntl_waitpid($pid, $status, WNOHANG) === $pid) {
                unset($workers[$pid]);
            }
        }
    } finally {
        foreach (array_keys($workers) as $pid) {
            if (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
        }
    }

    DB::reconnect();
    $callsPerTool = intdiv($workerCount * $requestsPerWorker, count($calls));
    expect($results)->toBe(array_fill(0, $workerCount, '{"failure":"","deadlocks":0}'))
        ->and(QuotaUsage::query()->sole()->used)->toBe($workerCount * $requestsPerWorker)
        ->and(AgentSession::query()->count())->toBe($callsPerTool)
        ->and(DB::table('gap_reports')->count())->toBe($callsPerTool)
        ->and(DB::table('agent_lessons')->count())->toBe($callsPerTool);
});
