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
use App\Models\AgentLesson;
use App\Models\AgentSession;
use App\Models\Company;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\QuotaUsage;
use App\Models\User;
use App\Services\AgentLessonService;
use App\Services\QuotaEnforcementService;
use App\Services\SessionPerimeterService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;
use Tests\Support\LessonEvidenceFixture;

it('serves parallel MCP reads, feedback, lesson capture and recall on one credential with a quota', function (): void {
    if (DB::connection()->getDriverName() !== 'mysql' || ! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('Needs MySQL and the pcntl and posix extensions.');
    }

    $runtimeConfig = [
        'instituta.mcp.enabled' => true,
        'cache.default' => 'database',
        'ai.embeddings.enabled' => false,
        'app.key' => 'base64:'.base64_encode(random_bytes(32)),
    ];
    config($runtimeConfig);
    $this->withoutVite();
    Notification::fake();
    $organisation = Organisation::factory()->create();
    $company = Company::factory()->for($organisation)->create();
    $product = Product::factory()->for($company)->create();
    $owner = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $source = app(ProvisionNativeSourceAction::class)->execute($product, $owner);
    $evidence = LessonEvidenceFixture::create($source);
    $item = Item::query()->findOrFail($evidence['item_id']);
    app(SettingsContract::class)->set(
        [AgentLessonService::CAPTURE_ENABLED => true, AgentLessonService::RECALL_ENABLED => true],
        ScopeRef::of('product', $product->id, $organisation->id),
    );
    $burst = 3;
    app(SettingsContract::class)->set(
        [AgentLessonService::DRAFT_RATE_PER_HOUR => 1, AgentLessonService::DRAFT_BURST => $burst],
        ScopeRef::of('organisation', $organisation->id, $organisation->id),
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
    $send = fn (string $tool, array $arguments, int $requestId = 1): TestResponse => $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => $requestId,
        'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => $arguments],
    ], [
        'Accept' => 'application/json, text/event-stream',
        'Authorization' => 'Bearer '.$issued['plain'],
    ]);
    $call = fn (string $tool, array $arguments, int $requestId = 1): TestResponse => $send($tool, $arguments, $requestId)->assertOk()->assertJsonPath('result.isError', false);
    $lessonArguments = [
        'kind' => 'lesson',
        'evidence' => [$evidence],
        'activity_type' => 'support',
        'outcome_kind' => 'mistake',
        'situation' => 'A return reply was drafted using the product help article.',
        'what_happened' => 'The draft omitted the eligibility condition.',
        'takeaway' => 'Check return eligibility before replying to a customer.',
        'scope' => ['product_id' => $product->id],
        'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'),
    ];
    $proposalId = $call('instituta_propose', $lessonArguments)->json('result.structuredContent.id');
    $this->actingAs($owner)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'product',
        SessionPerimeterService::SESSION_SCOPE_ID => $product->id,
    ]);
    $hash = $this->get(route('review.proposals.show', $proposalId))->viewData('page')['props']['lesson']['review_hash'];
    $this->patch(route('review.proposals.update', $proposalId), [
        'status' => 'accepted',
        'is_lesson_removing_check' => false, 'lesson_review_hash' => $hash,
    ])->assertSessionHasNoErrors();
    $lessonId = AgentLesson::query()->where('proposal_id', $proposalId)->sole()->id;
    $sharedSession = $call('instituta_context', ['q' => 'Plan an office relocation'])
        ->assertJsonPath('result.structuredContent.lessons', [])->json('result.structuredContent.session');
    $recallArguments = ['q' => 'return policy', 'lesson_focus' => 'Check the return reply against the product help article.'];
    app(QuotaEnforcementService::class)->setLimit(ScopeTypeEnum::Organisation, $organisation->id, QuotaMetricEnum::ContractCalls, 1000);

    $calls = [
        ['instituta_context', $recallArguments, 'session'],
        ['instituta_search', ['q' => 'return policy', 'mode' => 'keyword'], 'results'],
        ['instituta_read', ['id' => $item->id], 'item'],
        ['instituta_feedback', ['kind' => 'missing', 'summary' => 'Document return eligibility.'], 'status'],
        ['instituta_propose', $lessonArguments, 'status'],
    ];

    // Close the fixture connection before forking. Workers also boot a fresh container
    // so the access evaluator cannot reuse its inherited committed-read session.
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
                $this->refreshApplication();
                config($runtimeConfig);
                Notification::fake();
                Exceptions::fake();
                $failure = '';
                $tool = 'instituta_context';
                $sharedDeliveries = 0;

                try {
                    $response = $call($tool, [...$recallArguments, 'session' => $sharedSession])
                        ->assertJsonPath('result.structuredContent.session', $sharedSession);
                    $sharedDeliveries = count($response->json('result.structuredContent.lessons') ?? []);

                    // Offset the sequence so both read and write tools are active throughout the run.
                    for ($request = 0; $request < $requestsPerWorker; $request++) {
                        [$tool, $arguments, $field] = $calls[($worker + $request) % count($calls)];
                        $response = $send($tool, $arguments, $request);
                        if ($tool === 'instituta_propose' && $response->json('result.isError') === true) {
                            $response->assertTooManyRequests()->assertHeader('Retry-After')->assertSee('[rate_limited]', false);

                            continue;
                        }
                        $response->assertOk()->assertJsonPath('result.isError', false)->assertJsonStructure(['result' => ['structuredContent' => [$field]]]);
                        if ($tool === 'instituta_context') {
                            $response->assertJsonPath('result.structuredContent.lessons.0.lesson_id', $lessonId);
                        }
                    }
                } catch (Throwable $exception) {
                    $reported = Exceptions::reported()[0] ?? $exception;
                    $failure = "$tool: ".$exception->getMessage().' '.$reported->getMessage();
                }

                $deadlocks = collect(Exceptions::reported())->filter(fn (Throwable $exception): bool => $exception instanceof QueryException
                    && (($exception->errorInfo[0] ?? null) === '40001' || ($exception->errorInfo[1] ?? null) === 1213))->count();
                fwrite($workerChannel, json_encode([
                    'failure' => $failure, 'deadlocks' => $deadlocks, 'shared_deliveries' => $sharedDeliveries,
                ], JSON_THROW_ON_ERROR));
                fclose($workerChannel);
                // Skip shutdown handlers for any inherited database handles.
                posix_kill(getmypid(), SIGKILL);
            }

            fclose($workerChannel);
            stream_set_timeout($parentChannel, 45);
            $workers[$pid] = $parentChannel;
        }

        $results = [];
        foreach ($workers as $pid => $channel) {
            $results[] = json_decode((string) stream_get_contents($channel), true, flags: JSON_THROW_ON_ERROR);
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
    expect(array_column($results, 'failure'))->toBe(array_fill(0, $workerCount, ''))
        ->and(array_sum(array_column($results, 'deadlocks')))->toBe(0)
        ->and(array_sum(array_column($results, 'shared_deliveries')))->toBe(1)
        // One draft was open before the workers started. A refused draft uses no quota.
        ->and(QuotaUsage::query()->sole()->used)->toBe($workerCount * ($requestsPerWorker + 1) - $callsPerTool + $burst - 1)
        ->and(AgentSession::query()->count())->toBe($callsPerTool + 1)
        ->and(DB::table('gap_reports')->count())->toBe($callsPerTool)
        // Parallel drafts of one key spend the burst exactly once.
        ->and(DB::table('agent_lessons')->count())->toBe($burst)
        ->and(DB::table('agent_lesson_deliveries')->where('lesson_id', $lessonId)->count())->toBe($callsPerTool + 1);
});
