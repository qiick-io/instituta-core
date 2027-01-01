<?php

declare(strict_types=1);

use App\Actions\ConfirmReviewDecisionsAction;
use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Enums\ReviewEntryResultEnum;
use App\Exceptions\McpDatabaseBudgetExhaustedException;
use App\Jobs\ProcessReviewDecisionsJob;
use App\Models\Company;
use App\Models\ContractCall;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\ReviewDecisionEntry;
use App\Models\ReviewDecisionSet;
use App\Models\User;
use App\Models\VaultVersion;
use App\Services\BrainRequestScopeService;
use App\Services\ContractAuditService;
use App\Services\Mcp\McpReadResponseService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Enums\ProtocolVersion;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * A review chunk holds the organisation row for update, blocking the read audit's foreign-key check.
 */
it('keeps a contended context when its audit can be queued durably', function (bool $canDefer): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This reproduces a MySQL lock wait.');
    }

    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false, 'database.connections.organisation_holder' => config('database.connections.mysql'),
        'queue.default' => $canDefer ? 'database' : 'sync', 'queue.failed.driver' => 'database-uuids']);
    $organisation = Organisation::factory()->create();
    $company = Company::factory()->for($organisation)->create();
    $product = Product::factory()->for($company)->create();
    $vault = VaultVersion::factory()->for($organisation)->create(['sequence' => 1]);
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

    if ($canDefer) {
        $response->assertOk()->assertJsonPath('result.isError', false)->assertJsonPath('result.structuredContent.snapshot', $vault->label);
        expect($response->json('result.structuredContent.session'))->toBeString()
            ->and(ContractCall::query()->where('tool_or_endpoint', 'instituta_context')->count())->toBe(0);
        $job = Queue::connection('database')->pop();
        expect($job)->not->toBeNull();
        $job?->fire();
        expect(ContractCall::query()->where('tool_or_endpoint', 'instituta_context')->sole()->agent_session_id)
            ->toBe($response->json('result.structuredContent.session'));
    } else {
        // Without durable replay, a read must still fail closed when it cannot commit its audit.
        $response->assertOk()->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', '[database_timeout] The MCP database time limit was reached. Narrow the request or try again later. Retry after 5 s.');
        expect($elapsedSeconds)->toBeGreaterThan(2.0);
    }
    Exceptions::assertReported(fn (McpDatabaseBudgetExhaustedException $exhaustion): bool => $exhaustion->context()['mcp_tool'] === 'instituta_context'
        && $exhaustion->context()['statement_driver_code'] === ($canDefer ? 3572 : 1205));

    // Without the competing lock the same call keeps its session and reports nothing.
    Exceptions::fake();
    expect($call()->assertOk()->json('result.structuredContent.session'))->toBeString();
    Exceptions::assertNotReported(McpDatabaseBudgetExhaustedException::class);
})->with(['database queue' => true, 'synchronous queue' => false]);

it('can start a lesson claim while a credential writer is finishing', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Exercises a MySQL shared lock.');
    }

    $organisation = Organisation::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(), $organisation, RoleEnum::Owner);
    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $organisation->id);
    expect($perimeter)->not->toBeNull();

    config(['database.connections.credential_holder' => DB::connection()->getConfig()]);
    $holder = DB::connection('credential_holder');
    $holder->beginTransaction();
    $holder->table('principals')->where('id', $principal->id)->lockForUpdate()->sole();

    // Let the writer commit as the reader joins the lock queue. An immediate lock
    // attempt instead hits the genuinely locked row and gets MySQL error 3572.
    DB::connection()->beforeExecuting(static function (string $sql) use ($holder): void {
        if ($holder->transactionLevel() > 0 && str_contains($sql, 'from `principals`') && str_ends_with($sql, 'lock in share mode')) {
            $holder->commit();
        }
    });

    try {
        $measurement = new McpReadResponseService;
        $measurement->measure(function () use ($measurement, $organisation, $perimeter): ResponseFactory {
            app(ContractAuditService::class)->recordRead('instituta_context', $perimeter);
            expect($measurement->beginLessonDelivery($organisation->id))->toBeTrue();

            return Response::structured(['response_token_estimate' => 1]);
        });

        expect(ContractCall::query()->where('organisation_id', $organisation->id)->sole()->response_token_estimate)->toBe(1);
    } finally {
        $holder->rollBack();
        DB::purge('credential_holder');
    }
});

/**
 * The review worker and an agent share the organisation: a context call made while a chunk is applying
 * waits for the chunk's commit, which comes before MCP's lock limit.
 */
it('answers a context call with its session while the review worker applies a long set', function (): void {
    if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('This runs the review worker in a second MySQL session.');
    }

    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false]);
    Queue::fake();
    Exceptions::fake();
    $this->withoutVite();
    $organisation = Organisation::factory()->create(['native_publish_mode' => 'always_review']);
    VaultVersion::factory()->for($organisation)->create(['sequence' => 1]);
    $owner = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $native = app(ProvisionNativeSourceAction::class)->execute($organisation, $owner);
    $proposals = array_map(static fn (int $number): string => Proposal::factory()->for($organisation)->for($native)->create([
        'scope_id' => $organisation->id, 'path' => "notes/{$number}.md", 'area' => 'inbox', 'action' => ProposalActionEnum::Create, 'status' => ProposalStatusEnum::Open,
        'body' => "# Note {$number}\n\nText.", 'proposed_by_principal_id' => $principal->id, 'client_kind' => 'web', 'frontmatter_changes' => null,
    ])->id, range(1, ConfirmReviewDecisionsAction::CHUNK_SIZE));
    // The agent's key belongs to the reviewer, as an agent key usually does.
    $plain = app(CreateApiKeyAction::class)->execute($principal, 'agent', ScopeTypeEnum::Organisation, $organisation->id, RoleEnum::Owner,
        VisibilityEnum::Internal, createdBy: $owner, expiresAt: now()->addDay())['plain'];

    $this->actingAs($owner)->withSession([SessionPerimeterService::SESSION_SCOPE_TYPE => 'organisation', SessionPerimeterService::SESSION_SCOPE_ID => $organisation->id])
        ->from(route('review.proposals.index'))->post(route('review.decisions.store'), ['decision' => 'approve', 'proposal_ids' => $proposals])->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    $this->post(route('review.decisions.confirm', $set), ['entry_ids' => $set->entries()->pluck('id')->all()])->assertSessionHasNoErrors();
    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Queued);
    // Production entries take about half a second each: twenty of them in one transaction would hold the organisation for six seconds.
    $resultFile = tempnam(sys_get_temp_dir(), 'review-worker-');
    $chunkFile = $resultFile.'.chunk';
    ReviewDecisionEntry::saving(static function (ReviewDecisionEntry $entry) use ($chunkFile): void {
        if ($entry->result !== null) {
            // Inside the chunk transaction, which now holds the organisation row.
            touch($chunkFile);
            usleep(300_000);
        }
    });

    $pid = pcntl_fork();
    if ($pid === -1) {
        unlink($resultFile);
        $this->markTestSkipped('The review worker could not be forked.');
    }
    if ($pid === 0) {
        // Its own connection: the inherited one stays referenced, so it is never closed under the parent.
        $inherited = DB::connection()->getPdo();
        DB::purge();
        $started = hrtime(true);
        try {
            app()->instance('request', Request::create('/'));
            auth()->forgetGuards();
            for ($jobs = 1; $jobs <= 50; $jobs++) {
                (new ProcessReviewDecisionsJob($set->id))->handle(app(ConfirmReviewDecisionsAction::class));
                if (! ReviewDecisionEntry::query()->where('review_decision_set_id', $set->id)->whereNull('result')->exists()) {
                    break;
                }
            }
            $outcome = "ok:{$jobs}";
        } catch (Throwable $exception) {
            $outcome = $exception::class.': '.$exception->getMessage();
        }
        file_put_contents($resultFile, json_encode(['outcome' => $outcome, 'seconds' => (hrtime(true) - $started) / 1e9]));
        // No shutdown handlers or destructors of the inherited test process.
        posix_kill(getmypid(), SIGKILL);
    }

    // Call while the worker is inside its first chunk.
    $deadline = time() + 20;
    while (! file_exists($chunkFile)) {
        // Only a child that waitpid reports as still running is ours to signal: a reaped PID can be reused.
        $reaped = pcntl_waitpid($pid, $status, WNOHANG);
        if ($reaped === 0 && time() > $deadline) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }
        if ($reaped !== 0 || time() > $deadline) {
            throw new RuntimeException('The review worker never opened a chunk: '.file_get_contents($resultFile));
        }
        usleep(10_000);
    }
    $started = hrtime(true);
    $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'instituta_context', 'arguments' => [
        'q' => 'notes', 'activity_type' => 'coding',
    ]]], ['Authorization' => 'Bearer '.$plain, 'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0]]);
    $callSeconds = (hrtime(true) - $started) / 1e9;
    pcntl_waitpid($pid, $status);
    /** @var array{outcome: string, seconds: float} $worker */
    $worker = json_decode((string) file_get_contents($resultFile), true);
    unlink($resultFile);
    @unlink($chunkFile);

    fwrite(STDERR, sprintf("\ncontext call beside the worker: %.2f s; worker: %s in %.2f s\n", $callSeconds, $worker['outcome'], $worker['seconds']));
    expect($worker['outcome'])->toStartWith('ok:')
        ->and($response->assertOk()->json('result.isError'))->toBeFalse()
        ->and($response->json('result.structuredContent.session'))->toBeString()
        ->and(ReviewDecisionEntry::query()->where('review_decision_set_id', $set->id)->where('result', ReviewEntryResultEnum::Applied)->count())->toBe(count($proposals));
    Exceptions::assertNotReported(McpDatabaseBudgetExhaustedException::class);
});
