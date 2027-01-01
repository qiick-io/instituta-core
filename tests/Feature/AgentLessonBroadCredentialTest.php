<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\EmbedAgentLessonAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Actions\PublishVaultSnapshotAction;
use App\Actions\RollUpBrainUsageAction;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\RuleSeverityEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\AgentLessonSignalEnum;
use App\Jobs\EmbedAgentLessonJob;
use App\Models\AgentLesson;
use App\Models\Company;
use App\Models\ContractCall;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\SectionEmbedding;
use App\Models\Source;
use App\Models\User;
use App\Models\VaultVersion;
use App\Services\AgentLessonService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\BrainEmbeddingService;
use App\Services\BrainReadingService;
use App\Services\BrainRequestScopeService;
use App\Services\Mcp\McpDatabaseBudgetService;
use App\Services\SearchIndexWriterService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\LessonEvidenceFixture;
use Tests\Support\LessonIndexReplayService;
use Tests\Support\SemanticLessonEvalService;

/** One credential for an organisation or a client proposes lessons for each product it covers, and for no other. */
beforeEach(function (): void {
    skipUnlessKeywordSearchSupported();
    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false]);
    $this->organisation = Organisation::factory()->create(['native_publish_mode' => 'direct']);
    $this->owner = User::factory()->create();
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $this->client = Company::factory()->for($this->organisation)->create();
    $this->alpha = broadProduct($this->client, 'alpha');
    $this->beta = broadProduct($this->client, 'beta');
    $this->gamma = broadProduct(Company::factory()->for($this->organisation)->create(), 'gamma');
    $this->wide = broadKey(ScopeTypeEnum::Organisation, $this->organisation->id);
});

function broadProduct(Company $company, string $slug): Product
{
    $product = Product::factory()->for($company)->create(['slug' => $slug, 'name' => ucfirst($slug)]);
    app(ProvisionNativeSourceAction::class)->execute($product, test()->owner);
    broadSwitches($product, true);

    return $product;
}

function broadSwitches(Product $product, bool $isOn): void
{
    app(SettingsContract::class)->set([
        AgentLessonService::CAPTURE_ENABLED => $isOn, AgentLessonService::RECALL_ENABLED => $isOn, AgentLessonSignalEnum::UserCorrection->settingKey() => $isOn,
    ], ScopeRef::of('product', $product->id, test()->organisation->id));
}

/** @param list<string> $paths */
function broadKey(ScopeTypeEnum $type, string $id, array $paths = []): string
{
    return app(CreateApiKeyAction::class)->execute(
        principal: test()->principal, name: 'agent', scopeType: $type, scopeId: $id, role: RoleEnum::Member,
        maxVisibility: VisibilityEnum::Internal, scopes: ['brain:read', 'brain:write'], createdBy: test()->owner, pathPrefixes: $paths,
    )['plain'];
}

/** @param array<string, mixed> $parameters */
function broadMcp(string $key, string $method, array $parameters, int $expectedStatus = 200): TestResponse
{
    return test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $parameters], [
        'Authorization' => 'Bearer '.$key, 'Accept' => 'application/json, text/event-stream',
    ])->assertStatus($expectedStatus);
}

/** @param array<string, mixed> $arguments @return array<string, mixed> */
function broadTool(string $key, string $tool, array $arguments, int $expectedStatus = 200): array
{
    return broadMcp($key, 'tools/call', ['name' => $tool, 'arguments' => $arguments], $expectedStatus)->json('result');
}

/** @return array{item_id: string, revision_id: string} */
function broadRecord(Product $product, string $path = 'tasks/record.md'): array
{
    return LessonEvidenceFixture::create(Source::query()->where('product_id', $product->id)->sole(), $path);
}

/** @param array{item_id: string, revision_id: string} $record @param array<string, mixed> $overrides @return array<string, mixed> */
function broadLesson(array $record, array $overrides = []): array
{
    return [
        'kind' => 'lesson', 'activity_type' => 'coding', 'outcome_kind' => 'mistake',
        'situation' => 'Changing a shared query.', 'what_happened' => 'One caller was missed and its check failed.',
        'takeaway' => 'List the callers of a shared query before the change.',
        'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'),
        'evidence' => [$record], 'signal' => 'user_correction', 'occurrence_ref' => $record['item_id'],
        ...$overrides,
    ];
}

function broadApprove(User $user, AgentLesson $lesson): void
{
    $perimeter = app(BrainRequestScopeService::class)->forScope($user->principals()->sole(), ScopeTypeEnum::Product, $lesson->product_id);
    $hash = app(BrainPerimeterActorResolverService::class)->forRecipient($user, fn () => app(AgentLessonService::class)->review($lesson, $perimeter)['review_hash']);
    // A saved session would bring back the product of an earlier approval.
    session()->invalidate();
    test()->actingAs($user)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'product', SessionPerimeterService::SESSION_SCOPE_ID => $lesson->product_id,
    ])->patch(route('review.proposals.update', $lesson->proposal_id), ['status' => 'accepted', 'is_lesson_removing_check' => false, 'lesson_review_hash' => $hash]);
}

/** A lesson that the only owner approved. */
/** @param array<string, mixed> $fields */
function broadPublished(Product $product, array $fields = [], string $path = 'tasks/record.md'): AgentLesson
{
    $record = broadRecord($product, $path);
    $id = broadTool(test()->wide, 'instituta_propose', broadLesson($record, ['product_id' => $product->id, ...$fields]))['structuredContent']['id'];
    $lesson = AgentLesson::query()->where('proposal_id', $id)->sole();
    broadApprove(test()->owner, $lesson);
    expect(Proposal::query()->findOrFail($id)->status->value)->toBe('accepted');

    return $lesson->refresh();
}

/** @param array<string, mixed> $arguments @return array<string, mixed> */
function broadContext(string $key, array $arguments = []): array
{
    return broadTool($key, 'instituta_context', ['q' => 'Changing a shared query', ...$arguments])['structuredContent'];
}

/** @param array<string, mixed> $arguments @param array<string, mixed> $overrides */
function broadOutcome(string $key, AgentLesson $lesson, string $session, string $task, array $arguments = [], array $overrides = []): string
{
    return broadTool($key, 'instituta_feedback', ['kind' => 'lesson_outcome', ...$arguments, 'lesson' => [
        'lesson_id' => $lesson->id, 'outcome' => 'repeated', 'session' => $session, 'occurrence_ref' => $task, ...$overrides,
    ]])['content'][0]['text'];
}

/** @return array<string, string> */
function broadLimits(string $key): array
{
    $me = json_decode(broadMcp($key, 'resources/read', ['uri' => 'instituta://me'])->json('result.contents.0.text'), true, flags: JSON_THROW_ON_ERROR);

    return array_column($me['limits'], 'message', 'topic');
}

it('lets one organisation key record and propose lessons for two products', function (): void {
    // A context session needs a published vault.
    broadRecord($this->alpha, 'help/shared-queries.md');
    foreach ([$this->alpha, $this->gamma] as $used => $product) {
        $context = broadTool($this->wide, 'instituta_context', ['q' => 'Change a shared query', 'product_id' => $product->id, 'include_agent_guide' => true])['structuredContent'];
        expect($context['agent_duties'])->toMatchArray(['propose_lesson_after' => array_column(AgentLessonSignalEnum::cases(), 'value'), 'limits' => [
            'rate_per_hour' => 30, 'burst' => 10, 'drafts_remaining' => 10 - $used, 'retry_after_seconds' => 0, 'open_drafts' => 5, 'open_drafts_remaining' => 5,
        ]])
            ->and($context['agent_duties']['how'])->toContain('Send product_id '.$product->id, 'action create, target native, path tasks/', 'same product_id');

        $record = broadTool($this->wide, 'instituta_propose', [
            'action' => 'create', 'target' => 'native', 'title' => 'Query change', 'path' => 'tasks/query-change.md',
            'body' => "# Query change\n\nOne caller was missed.", 'product_id' => $product->id,
        ])['structuredContent'];
        expect($record['status'])->toBe('applied');
        $item = broadTool($this->wide, 'instituta_read', ['id' => $record['stable_key']])['structuredContent']['item'];
        expect(Item::query()->findOrFail($item['id'])->product_id)->toBe($product->id);

        $result = broadTool($this->wide, 'instituta_propose', broadLesson(
            ['item_id' => $item['id'], 'revision_id' => $item['citation']['revision_id']],
            // The session was opened with the whole organisation as its scope.
            ['product_id' => $product->id, 'session' => $context['session']],
        ));
        expect($result['isError'])->toBeFalse((string) $result['content'][0]['text'])
            ->and($result['structuredContent'])->toMatchArray(['status' => 'open', 'routing_reason' => 'lesson_requires_review']);
        $proposal = Proposal::query()->findOrFail($result['structuredContent']['id']);
        expect($proposal->scope_type)->toBe(ScopeTypeEnum::Product)->and($proposal->scope_id)->toBe($product->id)
            ->and($proposal->company_id)->toBe($product->company_id);
    }
    expect(AgentLesson::query()->pluck('product_id')->all())->toEqualCanonicalizing([$this->alpha->id, $this->gamma->id]);
});

it('refuses products outside a client key with one answer and names the products it covers', function (): void {
    $key = broadKey(ScopeTypeEnum::Company, $this->client->id);
    $foreign = broadRecord($this->gamma);
    $elsewhere = Product::factory()->for(Company::factory()->for(Organisation::factory()->create())->create())->create();
    $refuse = fn (mixed $productId): string => tap(broadTool($key, 'instituta_propose', broadLesson($foreign, ['product_id' => $productId])), fn (array $result) => expect($result['isError'])->toBeTrue())['content'][0]['text'];

    $refusals = array_unique(array_map($refuse, [$this->gamma->id, $elsewhere->id, '01a2a20e-0000-7000-8000-000000000000', 'gamma', ['x']]));
    expect($refusals)->toHaveCount(1)
        ->and($refusals[0])->toContain('[out_of_perimeter]', 'covers a client', 'alpha '.$this->alpha->id, 'beta '.$this->beta->id)->not->toContain('gamma', $this->gamma->id)
        ->and($refuse(null))->toContain('[validation_failed]', 'product_id is missing', 'alpha '.$this->alpha->id);
    foreach (['tasks/note.md', 'tasks/other.md'] as $path) {
        expect(broadTool($key, 'instituta_propose', ['action' => 'create', 'target' => 'native', 'title' => 'Note', 'path' => $path, 'body' => '# Note', 'product_id' => $this->gamma->id])['content'][0]['text'])
            ->toContain('[out_of_perimeter]');
    }
    $this->assertDatabaseEmpty('proposals');

    expect(broadTool($key, 'instituta_propose', broadLesson(broadRecord($this->beta), ['product_id' => $this->beta->id]))['structuredContent']['status'])->toBe('open');
});

it('accepts only evidence and task records that the product itself can read', function (): void {
    $alpha = broadRecord($this->alpha);
    $gamma = broadRecord($this->gamma);
    $propose = fn (array $evidence, string $task): string => broadTool($this->wide, 'instituta_propose', broadLesson($evidence, ['product_id' => $this->alpha->id, 'occurrence_ref' => $task]))['content'][0]['text'];

    // The key reads both products, but readers of alpha must not learn about another client.
    expect($propose($gamma, $alpha['item_id']))->toContain('[invalid_change]', 'pinned record')
        ->and($propose($alpha, $gamma['item_id']))->toContain('[not_found]');
    $this->assertDatabaseEmpty('proposals');
});

it('keeps product_id to lessons and their task records, and needs capture for both', function (): void {
    $create = ['action' => 'create', 'target' => 'native', 'title' => 'Note', 'path' => 'tasks/note.md', 'body' => '# Note', 'product_id' => $this->alpha->id];
    $text = fn (array $arguments): string => broadTool($this->wide, 'instituta_propose', $arguments)['content'][0]['text'];

    expect($text([...$create, 'path' => 'help/note.md']))->toContain('[validation_failed]', 'only for a lesson or its task record')
        ->and($text([...$create, 'path' => 'agent-lessons/note.md']))->toContain('[validation_failed]')
        ->and($text(['action' => 'create', 'title' => 'Note', 'path' => 'tasks/note.md', 'body' => '# Note', 'product_id' => $this->alpha->id]))->toContain('[validation_failed]');
    broadSwitches($this->alpha, false);
    expect($text($create))->toContain('[out_of_perimeter]', 'Lesson proposals are off for this product')
        ->and($text(broadLesson(broadRecord($this->alpha), ['product_id' => $this->alpha->id])))->toContain('[out_of_perimeter]', 'Lesson proposals are off for this product');
    $this->assertDatabaseEmpty('proposals');
});

it('shares a credential burst across products and counts open drafts per issuer', function (): void {
    $this->freezeSecond();
    app(SettingsContract::class)->set([AgentLessonService::DRAFT_BURST => 2], ScopeRef::of('organisation', $this->organisation->id, $this->organisation->id));
    [$alpha, $beta] = [broadRecord($this->alpha), broadRecord($this->beta)];
    $second = broadKey(ScopeTypeEnum::Company, $this->client->id);
    $propose = fn (string $key, Product $product, array $record, int $number, int $status = 200): string => broadTool($key, 'instituta_propose', broadLesson($record, ['product_id' => $product->id, 'takeaway' => 'Check condition '.$number.'.']), $status)['content'][0]['text'];

    expect($propose($this->wide, $this->alpha, $alpha, 1))->toContain('queued_for_review')
        ->and($propose($this->wide, $this->beta, $beta, 2))->toContain('queued_for_review')
        ->and($propose($this->wide, $this->alpha, $alpha, 3, 429))->toContain('[rate_limited]', 'Retry after 120 s.')
        ->and(broadLimits($this->wide)['lessons'])->toContain('alpha '.$this->alpha->id.' (limit for lesson drafts reached)', 'beta '.$this->beta->id.' (limit for lesson drafts reached)')
        ->and($propose($second, $this->alpha, $alpha, 3))->toContain('queued_for_review');
});

it('says in the identity and the first context which product_id is missing', function (): void {
    broadSwitches($this->beta, false);

    expect(broadLimits($this->wide)['lessons'])->toContain('covers the organisation', 'need the product_id', 'alpha '.$this->alpha->id.' (ready)', 'beta '.$this->beta->id.' (lesson proposals are off)', 'gamma')
        ->and(broadLimits(broadKey(ScopeTypeEnum::Company, $this->client->id))['lessons'])->toContain('covers a client')->not->toContain('gamma')
        ->and(broadLimits(broadKey(ScopeTypeEnum::Organisation, $this->organisation->id, ['notes']))['lessons'])->toContain('agent-lessons')->not->toContain('product_id');

    $duties = broadTool($this->wide, 'instituta_context', ['q' => 'Change a shared query'])['structuredContent']['agent_duties'];
    expect($duties['propose_lesson_after'])->toBe([])->and($duties['how'])->toContain('product_id')
        ->and(broadTool($this->wide, 'instituta_context', ['q' => 'Change a shared query', 'product_id' => $this->beta->id])['structuredContent'])->not->toHaveKey('agent_duties');
});

it('lets a key limited to the lesson folders propose, and a single-product key leave product_id out', function (): void {
    $record = broadRecord($this->alpha);
    $limited = broadKey(ScopeTypeEnum::Organisation, $this->organisation->id, ['agent-lessons', 'tasks']);
    $single = broadKey(ScopeTypeEnum::Product, $this->alpha->id);

    expect(broadTool($limited, 'instituta_propose', broadLesson($record, ['product_id' => $this->alpha->id]))['isError'])->toBeFalse()
        ->and(broadTool($single, 'instituta_propose', broadLesson($record, ['takeaway' => 'Check every caller.']))['isError'])->toBeFalse()
        ->and(broadTool($single, 'instituta_propose', broadLesson($record, ['product_id' => $this->beta->id]))['content'][0]['text'])->toContain('[out_of_perimeter]', $this->alpha->id)
        ->and(broadTool($single, 'instituta_propose', broadLesson($record, ['product_id' => $this->alpha->id, 'scope' => ['product_id' => $this->beta->id]]))['content'][0]['text'])->toContain('[validation_failed]');
});

it('still needs another reviewer than the issuer of an organisation key', function (): void {
    $reviewer = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($reviewer, $this->organisation, RoleEnum::Owner);
    $id = broadTool($this->wide, 'instituta_propose', broadLesson(broadRecord($this->alpha), ['product_id' => $this->alpha->id]))['structuredContent']['id'];
    $lesson = AgentLesson::query()->where('proposal_id', $id)->sole();

    broadApprove($this->owner, $lesson);
    expect(Proposal::query()->findOrFail($id)->status->value)->toBe('open');
    broadApprove($reviewer, $lesson);
    expect(Proposal::query()->findOrFail($id)->status->value)->toBe('accepted');
});

it('stops covering a product that moved to another client', function (): void {
    $key = broadKey(ScopeTypeEnum::Company, $this->client->id);
    $record = broadRecord($this->alpha);
    DB::table('products')->where('id', $this->alpha->id)->update(['company_id' => $this->gamma->company_id]);

    expect(broadTool($key, 'instituta_propose', broadLesson($record, ['product_id' => $this->alpha->id]))['content'][0]['text'])->toContain('[out_of_perimeter]');
});

it('gives a broader key the lessons of the product it selects or names, and of no other', function (): void {
    $alpha = broadPublished($this->alpha);
    $gamma = broadPublished($this->gamma);
    $client = broadKey(ScopeTypeEnum::Company, $this->client->id);
    $ids = fn (string $key, array $arguments = []): array => array_column(broadContext($key, $arguments)['lessons'] ?? [], 'lesson_id');

    expect($ids($this->wide, ['product_id' => $this->alpha->id]))->toBe([$alpha->id])
        ->and($ids($this->wide, ['product_id' => $this->gamma->id]))->toBe([$gamma->id])
        ->and($ids($client, ['product_id' => $this->alpha->id]))->toBe([$alpha->id])
        ->and($ids($this->wide, ['product_id' => $this->beta->id]))->toBe([])
        // Without a selection the task has to name exactly one product that the key covers.
        ->and(broadContext($this->wide))->toMatchArray(['lessons' => [], 'lessons_reason' => 'product_required'])
        ->and($ids($this->wide, ['q' => 'Changing a shared query in Alpha']))->toBe([$alpha->id])
        ->and($ids($this->wide, ['q' => 'Changing a shared query in Alpha and Gamma']))->toBe([])
        ->and($ids($client, ['q' => 'Changing a shared query in Gamma']))->toBe([])
        ->and($ids(broadKey(ScopeTypeEnum::Product, $this->alpha->id)))->toBe([$alpha->id])
        ->and(broadContext($this->wide, ['q' => 'Changing a shared query in Alpha'])['agent_duties']['how'])->toContain('Send product_id '.$this->alpha->id)
        ->and(broadTool($client, 'instituta_context', ['q' => 'Changing a shared query', 'product_id' => $this->gamma->id])['content'][0]['text'])->toContain('[validation_failed]');

    $read = fn (string $key, AgentLesson $lesson): array => broadTool($key, 'instituta_read', ['id' => $lesson->item_id, 'anchor' => AgentLessonService::ANCHOR]);
    $hidden = $read($client, $gamma);
    $missing = broadTool($client, 'instituta_read', ['id' => (string) Str::uuid(), 'anchor' => AgentLessonService::ANCHOR]);
    expect($read($this->wide, $alpha)['content'][0]['text'])->toContain($alpha->takeaway)
        ->and($hidden['isError'])->toBeTrue()
        ->and($hidden['content'][0]['text'])->toStartWith('[not_found]')
        ->and($hidden)->toBe($missing)
        // The citation path and the lesson ID open the lesson without its anchor.
        ->and(broadTool($this->wide, 'instituta_read', ['id' => AgentLessonService::path($alpha->id)])['structuredContent']['section']['markdown'] ?? '')->toContain($alpha->takeaway)
        ->and(broadTool($this->wide, 'instituta_read', ['id' => $alpha->id])['structuredContent']['section']['markdown'] ?? '')->toContain($alpha->takeaway)
        ->and(broadTool($client, 'instituta_read', ['id' => AgentLessonService::path($gamma->id)]))->toBe($missing);
    // A hidden lesson costs one audited read, which also carries its quota unit, like a plain miss.
    $cost = function (array $arguments) use ($client): int {
        $before = ContractCall::query()->count();
        broadTool($client, 'instituta_read', $arguments);

        return ContractCall::query()->count() - $before;
    };
    expect($cost(['id' => $gamma->id]))->toBe($cost(['id' => (string) Str::uuid()]))->toBe(1)
        ->and($cost(['id' => $gamma->item_id]))->toBe(1)
        ->and($cost(['id' => $alpha->id]))->toBe(1);

    app(SettingsContract::class)->set([AgentLessonService::RECALL_ENABLED => false], ScopeRef::of('product', $this->alpha->id, $this->organisation->id));
    expect($ids($this->wide, ['product_id' => $this->alpha->id]))->toBe([]);
});

it('audits a response when the optional cutoff interrupts the lesson claim', function (): void {
    $connection = DB::connection();
    if (! in_array($connection->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('This regression needs an engine with the MCP database budget enabled.');
    }

    $elapsedNanoseconds = 0;
    $connection->beforeExecuting(static function (string $query) use (&$elapsedNanoseconds): void {
        if (str_starts_with($query, 'insert') && str_contains($query, 'agent_lesson_deliveries')) {
            $elapsedNanoseconds = 7_500_000_000;
        }
    });
    broadPublished($this->alpha);
    app()->bind(McpDatabaseBudgetService::class, static function () use (&$elapsedNanoseconds): McpDatabaseBudgetService {
        return new McpDatabaseBudgetService(static function () use (&$elapsedNanoseconds): int {
            return $elapsedNanoseconds;
        });
    });

    expect(broadContext($this->wide, ['product_id' => $this->alpha->id]))
        ->toMatchArray(['lessons' => [], 'lessons_reason' => 'unavailable'])
        ->and(ContractCall::query()->where('organisation_id', $this->organisation->id)->where('tool_or_endpoint', 'instituta_context')->sole()->response_token_estimate)->toBeGreaterThan(0)
        ->and(DB::table('agent_lesson_deliveries')->count())->toBe(0);
});

it('keeps context when a lesson lock is busy and delivers the lesson once on a focused retry', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Exercises a MySQL NOWAIT refusal.');
    }

    $lesson = broadPublished($this->alpha);
    $remainingRefusals = PHP_INT_MAX;
    DB::connection()->beforeExecuting(static function (string $query) use (&$remainingRefusals): void {
        if ($remainingRefusals > 0 && str_contains($query, 'from `organisations`') && str_ends_with($query, 'for share nowait')) {
            $remainingRefusals--;
            $failure = new PDOException('Statement aborted because a lock was busy.');
            $failure->errorInfo = ['HY000', 3572, 'Statement aborted because a lock was busy.'];

            throw $failure;
        }
    });

    $pack = broadContext($this->wide, ['product_id' => $this->alpha->id]);
    $remainingRefusals = 0;
    expect($pack)->toMatchArray(['lessons' => [], 'lessons_reason' => 'unavailable'])
        ->and($pack['message'])->toContain('Retry in 5 s with the same session and lesson_focus')
        ->and(ContractCall::query()->where('agent_session_id', $pack['session'])->sole()->response_token_estimate)->toBeGreaterThan(0);
    $this->assertDatabaseEmpty('agent_lesson_deliveries');

    $retry = ['q' => null, 'session' => $pack['session'], 'lesson_focus' => 'Shared query'];
    expect(broadContext($this->wide, [...$retry, 'lesson_focus' => 'Plan dashboard keyboard navigation'])['lessons'])->toBe([]);
    $remainingRefusals = 1;
    expect(array_column(broadContext($this->wide, $retry)['lessons'], 'lesson_id'))->toBe([$lesson->id])
        ->and(broadContext($this->wide, $retry)['lessons'])->toBe([])
        ->and(DB::table('brain_item_days')->where('item_id', $lesson->item_id)->value('lesson_deliveries'))->toBe(1);

    app(RollUpBrainUsageAction::class)->execute();
    app(RollUpBrainUsageAction::class)->execute();
    expect(DB::table('brain_item_days')->where('item_id', $lesson->item_id)->value('lesson_deliveries'))->toBe(1);
});

it('withholds a lesson from a broader key that cannot read its task record', function (): void {
    broadPublished($this->alpha);
    $limited = broadKey(ScopeTypeEnum::Organisation, $this->organisation->id, ['agent-lessons']);
    $allowed = broadKey(ScopeTypeEnum::Organisation, $this->organisation->id, ['agent-lessons', 'tasks']);

    expect(broadContext($limited, ['product_id' => $this->alpha->id])['lessons'])->toBe([])
        ->and(broadContext($allowed, ['product_id' => $this->alpha->id])['lessons'])->not->toBeEmpty();
});

it('remembers the original product and activity for context follow-ups', function (bool $isLegacySession): void {
    $coding = broadPublished($this->alpha);
    $support = broadPublished($this->alpha, ['activity_type' => 'support'], 'tasks/support-record.md');
    $other = broadPublished($this->beta);
    $key = broadKey(ScopeTypeEnum::Company, $this->client->id);
    $task = ['q' => 'Plan dashboard keyboard navigation', 'product_id' => $this->alpha->id, 'activity_type' => 'coding'];
    $initial = broadContext($key, $task);
    expect($initial['lessons'])->toBe([]);
    $this->assertDatabaseHas('agent_sessions', [
        'id' => $initial['session'], 'context_product_id' => $this->alpha->id, 'context_activity_type' => 'coding',
    ]);
    if ($isLegacySession) {
        DB::table('agent_sessions')->where('id', $initial['session'])->update(['context_product_id' => null, 'context_activity_type' => null]);
    }

    $followUp = ['q' => $task['q'], 'session' => $initial['session'], 'lesson_focus' => 'Shared query', 'budget' => 8000];
    expect(broadTool($key, 'instituta_context', [...$followUp, 'product_id' => $this->gamma->id])['content'][0]['text'])->toContain('[validation_failed]');
    expect(array_column(broadContext($key, [...$followUp, 'product_id' => $this->beta->id])['lessons'], 'lesson_id'))->toBe([$other->id]);

    $answer = broadContext($key, $followUp);
    expect($answer['session'])->toBe($initial['session'])
        ->and($answer['product_id'])->toBe($this->alpha->id)
        ->and(array_column($answer['lessons'], 'lesson_id'))->toBe([$coding->id]);
    expect(array_column(broadContext($key, [...$followUp, 'activity_type' => 'support'])['lessons'], 'lesson_id'))->toBe([$support->id]);
    expect(broadContext($key, $followUp)['lessons'])->toBe([]);
})->with(['stored defaults' => false, 'opening audit fallback' => true]);

it('explains empty recall to broader credentials within their access', function (): void {
    $keys = [];
    foreach ([ScopeTypeEnum::Organisation, ScopeTypeEnum::Company] as $scopeType) {
        $keys[] = app(CreateApiKeyAction::class)->execute(
            principal: $this->principal, name: 'full reader', scopeType: $scopeType,
            scopeId: $scopeType === ScopeTypeEnum::Organisation ? $this->organisation->id : $this->client->id,
            role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Restricted, scopes: ['brain:read'],
        )['plain'];
    }
    $coding = ['product_id' => $this->alpha->id, 'activity_type' => 'coding'];
    $support = [...$coding, 'activity_type' => 'support'];
    foreach ($keys as $key) {
        expect(broadContext($key, $coding))->toMatchArray(['lessons' => [], 'lessons_reason' => 'no_snapshot']);
    }

    broadRecord($this->alpha, 'tasks/visible.md');
    $limited = broadKey(ScopeTypeEnum::Organisation, $this->organisation->id, ['agent-lessons', 'tasks/visible.md']);
    expect(broadContext($limited, $support))->toMatchArray(['lessons' => [], 'lessons_reason' => 'none_matched']);
    foreach ($keys as $key) {
        expect(broadContext($key, $coding))->toMatchArray(['lessons' => [], 'lessons_reason' => 'none_published']);
    }

    $lesson = broadPublished($this->alpha);
    $answer = broadContext($limited, $support);
    expect($answer)->toMatchArray(['lessons' => [], 'lessons_reason' => 'none_matched']);
    expect(json_encode($answer))->not->toContain($lesson->id);
    expect(broadContext($this->wide, $support))->toMatchArray(['lessons' => [], 'lessons_reason' => 'activity_filtered']);
    foreach ($keys as $key) {
        expect(broadContext($key, $support))->toMatchArray(['lessons' => [], 'lessons_reason' => 'activity_filtered'])
            ->and(broadContext($key, [...$coding, 'q' => 'Measure invoice rounding'])['lessons_reason'])->toBe('none_matched');
    }
});

it('recalls a matching short focus during a longer coding task within the lesson audience', function (): void {
    $record = broadRecord($this->alpha);
    $proposalId = broadTool($this->wide, 'instituta_propose', broadLesson($record, [
        'product_id' => $this->alpha->id,
        'situation' => 'A merge conflict arose in the generated permission catalogue after two branches changed overlapping policy entries during a shared dependency upgrade.',
        'what_happened' => 'Resolving the generated file by hand dropped a permission from one branch.',
        'takeaway' => 'Resolve the permission declarations first and regenerate the catalogue from both branches.',
    ]))['structuredContent']['id'];
    $lesson = AgentLesson::query()->where('proposal_id', $proposalId)->sole();
    broadApprove($this->owner, $lesson);
    expect(Proposal::query()->findOrFail($proposalId)->status->value)->toBe('accepted');

    $task = [
        'q' => 'Add keyboard navigation to dashboard widgets and verify focus order, responsive layouts, and screen reader announcements.',
        'product_id' => $this->alpha->id,
        'activity_type' => 'coding',
        'budget' => 8000,
    ];
    $initial = broadContext($this->wide, [...$task, 'lesson_focus' => 'Catalogue export formatting']);
    expect($initial)->toMatchArray(['lessons' => [], 'lessons_reason' => 'none_matched']);

    $step = [...$task, 'lesson_focus' => 'Merge conflicts'];
    $limited = broadKey(ScopeTypeEnum::Organisation, $this->organisation->id, ['agent-lessons']);
    expect(broadContext($limited, $step))->toMatchArray(['lessons' => [], 'lessons_reason' => 'none_matched']);

    $followUp = broadContext($this->wide, [...$step, 'session' => $initial['session']]);
    expect($followUp['session'])->toBe($initial['session'])
        ->and(array_column($followUp['lessons'], 'lesson_id'))->toBe([$lesson->id]);
    $this->assertDatabaseCount('agent_lesson_deliveries', 1);
});

it('excludes lessons outside the index product, activity, paths, evidence, approval and pinned snapshot', function (): void {
    config(['instituta.mcp.is_lesson_index_enabled' => true]);
    $reader = broadKey(ScopeTypeEnum::Organisation, $this->organisation->id, ['agent-lessons', 'tasks/shared']);
    $visible = broadPublished($this->alpha, [], 'tasks/shared/visible.md');
    $this->travel(1)->minutes();
    broadPublished($this->beta, [], 'tasks/shared/foreign.md');
    broadPublished($this->alpha, ['activity_type' => 'writing'], 'tasks/shared/writing.md');
    $this->travel(1)->minutes();
    broadPublished($this->alpha, ['situation' => 'Updating a delivery address on a dispatched parcel.'], 'tasks/private/hidden.md');
    $stale = broadPublished($this->alpha, ['situation' => 'Sorting a damaged shipment after the warehouse closes.'], 'tasks/shared/stale.md');
    $stale->forceFill(['situation' => 'Receiving a revised invoice for an old billing period.'])->save();
    $this->travel(1)->minutes();
    $expiring = broadPublished($this->alpha, [
        'situation' => 'Documenting a damaged sample before it is returned.',
        'expires_at' => now('UTC')->addMinute()->format('Y-m-d\TH:i:s\Z'),
    ], 'tasks/shared/expiring.md');
    $this->travel(2)->minutes();
    $call = ['q' => 'Organise the onboarding presentation', 'product_id' => $this->alpha->id, 'activity_type' => 'coding', 'budget' => 8000];
    $initial = broadContext($reader, $call);
    $ids = static fn (array $pack): array => array_map(static fn (string $line): string => explode(' ', $line, 2)[0], $pack['lesson_index']['lines']);
    expect($ids($initial))->toBe([$visible->item_id]);
    expect(broadTool($reader, 'instituta_read', ['id' => $expiring->item_id, 'session' => $initial['session']])['isError'])->toBeTrue();

    $later = broadPublished($this->alpha, ['situation' => 'Migrating customer history into the new billing cycle.'], 'tasks/shared/later.md');
    $pinned = broadContext($reader, ['q' => null, 'session' => $initial['session'], 'lesson_focus' => 'Onboarding presentation', 'budget' => 8000]);
    expect($ids($pinned))->toBe([$visible->item_id])
        ->and($ids(broadContext($reader, $call)))->toEqualCanonicalizing([$visible->item_id, $later->item_id]);
    expect(broadTool($reader, 'instituta_read', ['id' => $later->item_id, 'session' => $initial['session']])['isError'])->toBeTrue();
    $this->assertDatabaseEmpty('agent_lesson_deliveries');
});

it('ranks the lesson index and reports when eligible rows exceed its cap', function (): void {
    config(['instituta.mcp.is_lesson_index_enabled' => true]);
    $closest = broadPublished($this->alpha, ['situation' => 'Examining ceramics for breakage.'], 'tasks/ceramics.md');
    for ($number = 1; $number <= 25; $number++) {
        $this->travel(2)->minutes();
        broadPublished($this->alpha, ['situation' => "Reconciling shipment {$number} against its invoice."], "tasks/shipment-{$number}.md");
    }

    $pack = broadContext($this->wide, ['q' => 'Ceramics', 'product_id' => $this->alpha->id, 'activity_type' => 'coding', 'budget' => 16000]);
    expect($pack['lessons'])->toBe([])
        ->and($pack['lesson_index'])->toMatchArray(['limit' => 25, 'is_truncated' => true])
        ->and($pack['lesson_index']['lines'])->toHaveCount(25)
        ->and($pack['lesson_index']['lines'][0])->toStartWith($closest->item_id.' ');
    $this->assertDatabaseEmpty('agent_lesson_deliveries');
});

it('rechecks a new governing conflict before delivering a previously offered lesson', function (): void {
    config(['instituta.mcp.is_lesson_index_enabled' => true]);
    $lesson = broadPublished($this->alpha, [
        'situation' => 'Reconciling an invoice from a closed billing period.',
        'takeaway' => 'Edit archived invoices to reconcile the amounts.',
    ]);
    $task = ['q' => 'Prepare the welcome meeting', 'product_id' => $this->alpha->id, 'activity_type' => 'coding', 'budget' => 8000];
    $initial = broadContext($this->wide, $task);
    expect($initial['lesson_index']['lines'][0])->toStartWith($lesson->item_id.' ');

    $source = Source::factory()->for($this->organisation)->create([
        'trust_level' => TrustLevelEnum::Authoritative, 'company_id' => null, 'product_id' => null,
    ]);
    $rule = Item::factory()->for($source)->create([
        'company_id' => null, 'product_id' => null, 'type' => 'rule', 'trust_level' => TrustLevelEnum::Authoritative,
        'severity' => RuleSeverityEnum::Must, 'status' => ItemStatusEnum::Active, 'stable_key' => 'invoice-policy', 'path' => 'rules/invoice-policy.md',
        'area' => 'policies', 'visibility' => VisibilityEnum::Internal, 'summary' => 'Never edit archived invoices.',
    ]);
    broadRecord($this->alpha, 'tasks/another-record.md');
    $latest = VaultVersion::query()->where('organisation_id', $this->organisation->id)->whereNotNull('sequence')->orderByDesc('sequence')->firstOrFail();
    app(PublishVaultSnapshotAction::class)->writeRevisions($latest, [$rule->id]);

    $read = broadTool($this->wide, 'instituta_read', ['id' => $lesson->item_id, 'session' => $initial['session']]);
    expect($read['isError'])->toBeTrue();
    $pinned = broadContext($this->wide, ['q' => null, 'session' => $initial['session'], 'lesson_focus' => 'Prepare the welcome meeting', 'budget' => 8000]);
    expect($pinned['lesson_index']['lines'])->toBe([]);
    $this->assertDatabaseEmpty('agent_lesson_deliveries');
});

it('evaluates coding recall across products and audiences', function (string $fixture, int $callCount, int $minimumRecall, array $lessonFixtures = [], ?array $fallbackScore = null): void {
    config(['instituta.mcp.is_lesson_index_enabled' => $fallbackScore !== null]);
    $dataset = Yaml::parseFile(__DIR__.'/../../evals/datasets/'.$fixture);
    $lessons = $dataset['lessons'];
    foreach ($lessonFixtures as $lessonFixture) {
        $lessons += Yaml::parseFile(__DIR__.'/../../evals/datasets/'.$lessonFixture)['lessons'];
    }
    $products = ['instituta' => $this->alpha, 'app-ui' => $this->beta, 'qiick-packages' => $this->gamma];
    foreach ($products as $slug => $product) {
        $product->forceFill(['slug' => $slug, 'name' => str_replace('-', ' ', $slug)])->save();
    }

    $approved = [];
    foreach ($lessons as $label => $fields) {
        $product = $products[$fields['product']];
        unset($fields['product']);
        $record = broadRecord($product, 'tasks/'.$label.'.md');
        $proposalId = broadTool($this->wide, 'instituta_propose', broadLesson($record, ['product_id' => $product->id, ...$fields]))['structuredContent']['id'];
        $lesson = AgentLesson::query()->where('proposal_id', $proposalId)->sole();
        broadApprove($this->owner, $lesson);
        expect(Proposal::query()->findOrFail($proposalId)->status->value)->toBe('accepted');
        $approved[$label] = $lesson->refresh();
        $this->travel(1)->minutes();
    }

    $limited = broadKey(ScopeTypeEnum::Organisation, $this->organisation->id, ['agent-lessons', 'tasks/internal-classes.md']);
    $clientKey = broadKey(ScopeTypeEnum::Company, $this->client->id);
    $productKey = broadKey(ScopeTypeEnum::Product, $this->alpha->id);
    $misses = [];
    $falsePositives = [];
    $unexpectedExtras = [];
    $positiveCount = 0;
    $falseControls = 0;
    $index = $fallbackScore === null ? null : new LessonIndexReplayService($fixture, $approved);
    SemanticLessonEvalService::prepare();
    $labels = array_flip(array_map(static fn (AgentLesson $lesson): string => $lesson->id, $approved));
    foreach ($dataset['calls'] as $label => $call) {
        $key = match ($call['key'] ?? (($call['is_limited'] ?? false) ? 'limited' : 'organisation')) {
            'organisation' => $this->wide,
            'client' => $clientKey,
            'product' => $productKey,
            'limited' => $limited,
        };
        $task = ['q' => $call['task'], 'product_id' => $products[$call['product']]->id, 'activity_type' => $call['activity_type'] ?? 'coding', 'budget' => 8000];
        $request = [...$task, 'lesson_focus' => $call['focus'] ?? null];
        if ($call['is_follow_up'] ?? false) {
            $initial = broadContext($key, [...$task, 'q' => $call['initial_task'] ?? $call['task']]);
            expect($initial['lessons'])->toBe([]);
            $request = ['q' => ($call['is_focus_only'] ?? false) ? null : $call['task'], 'session' => $initial['session'], 'lesson_focus' => $call['focus'] ?? null, 'budget' => 8000];
        }
        $answer = broadContext($key, $request);
        if ($call['is_follow_up'] ?? false) {
            expect($answer['session'])->toBe($request['session']);
        }
        $lesson = isset($call['expected']) ? $approved[$call['expected']] : null;
        $actual = $index?->deliver($answer, static fn (array $sections): array => broadTool($key, 'instituta_read', [
            'sections' => $sections, 'session' => $answer['session'],
        ])['structuredContent']['sections']) ?? array_column($answer['lessons'], 'lesson_id');
        if ($lesson !== null) {
            $positiveCount++;
            if (! in_array($lesson->id, $actual, true)) {
                $misses[] = $label;
            }
        }
        $extra = array_diff($actual, $lesson === null ? [] : [$lesson->id]);
        if ($extra !== []) {
            $falseControls += (int) ($lesson === null);
            $falsePositives[$label] = array_map(static fn (string $id): string => $labels[$id], array_values($extra));
            $unexpected = array_diff($falsePositives[$label], $call['known_extras'] ?? []);
            if ($unexpected !== []) {
                $unexpectedExtras[$label] = array_values($unexpected);
            }
        }
        foreach ($answer['lessons'] as $entry) {
            $delivered = $approved[$labels[$entry['lesson_id']]];
            expect($delivered->product_id)->toBe($products[$call['product']]->id)
                ->and($entry)->toMatchArray(['markdown' => '> '.$delivered->takeaway, 'trust' => 'untrusted', 'authority' => 'evidence']);
        }
    }

    expect(count($dataset['calls']))->toBe($callCount);
    $recalled = $positiveCount - count($misses);
    if (SemanticLessonEvalService::isReporting()) {
        SemanticLessonEvalService::report($fixture, [
            'recalled' => $recalled, 'expected_deliveries' => $positiveCount, 'false_controls' => $falseControls,
            'controls' => $callCount - $positiveCount, 'extra_deliveries' => array_sum(array_map(count(...), $falsePositives)),
            'misses' => $misses, 'extras_by_case' => $falsePositives,
        ]);

        return;
    }

    $summary = "$recalled/$positiveCount recalled. Misses: ".implode(', ', $misses)
        .'. False positives: '.json_encode($falsePositives, JSON_THROW_ON_ERROR);
    if ($index !== null) {
        $index->assertComplete();
        expect([$recalled, array_sum(array_map(count(...), $falsePositives)), $falseControls])->toBe($fallbackScore, $summary);

        return;
    }
    expect($recalled >= $minimumRecall)->toBeTrue($summary);
    if (isset($dataset['expected_misses'])) {
        expect($misses)->toEqualCanonicalizing($dataset['expected_misses'], $summary);
    }
    expect($unexpectedExtras)->toBe([], $summary);
})->with([
    'original' => ['lesson-recall-coding.yaml', 31, 21],
    'independent review' => ['lesson-recall-review.yaml', 42, 28],
    'reviewed wording' => ['lesson-recall-reviewed-wording.yaml', 17, 6],
    'held-out tasks and decoys' => ['lesson-recall-paraphrases.yaml', 27, 7, ['lesson-recall-reviewed-wording.yaml']],
    ...(! SemanticLessonEvalService::isReporting() ? [
        'index fallback, original' => ['lesson-recall-coding.yaml', 31, 0, [], [21, 2, 0]],
        'index fallback, independent review' => ['lesson-recall-review.yaml', 42, 0, [], [31, 5, 0]],
        'index fallback, reviewed wording' => ['lesson-recall-reviewed-wording.yaml', 17, 0, [], [7, 1, 1]],
        'index fallback, held-out tasks and decoys' => ['lesson-recall-paraphrases.yaml', 27, 0, ['lesson-recall-reviewed-wording.yaml'], [12, 1, 1]],
        'index fallback, additional Italian tasks' => ['lesson-recall-research-italian.yaml', 16, 0, ['lesson-recall-reviewed-wording.yaml'], [8, 0, 0]],
        'index fallback, additional English paraphrases' => ['lesson-recall-research-paraphrase.yaml', 16, 0, ['lesson-recall-reviewed-wording.yaml'], [8, 0, 0]],
        'index fallback, trigger phrase holdout' => ['lesson-recall-trigger-holdout.yaml', 16, 0, [
            'lesson-recall-coding.yaml', 'lesson-recall-reviewed-wording.yaml', 'lesson-recall-paraphrases.yaml',
        ], [2, 2, 2]],
        'index fallback, non-coding holdout extension' => ['lesson-recall-noncoding-holdout.yaml', 8, 0, [], [4, 1, 1]],
    ] : []),
]);

it('embeds only reviewed fields and bounded task keywords when only lesson recall is enabled', function (): void {
    $lesson = broadPublished($this->alpha, [
        'situation' => 'An asynchronous notification was dispatched repeatedly.',
        'takeaway' => 'Deduplicate outgoing alerts using a stable dispatch identifier.',
    ], 'tasks/notification.md');
    $decoy = broadPublished($this->alpha, [
        'situation' => 'Thumbnail rendering used a large image.',
        'takeaway' => 'Downsample raster previews before colour correction.',
    ], 'tasks/thumbnail.md');
    $other = broadPublished($this->beta, [], 'tasks/other-product.md');
    expect(SectionEmbedding::query()->count())->toBe(0);

    config([
        'ai.embeddings.lesson_recall_enabled' => true,
        'ai.embeddings.lesson_cosine_floor' => null,
        'ai.embeddings.dimensions' => 2,
        'ai.embeddings.model_version' => '1',
        'ai.default_for_embeddings' => 'openai-compatible',
        'ai.providers.openai-compatible.url' => 'http://127.0.0.1:11434/v1',
        'ai.providers.openai-compatible.key' => 'fixture-key',
        'ai.providers.openai-compatible.models.embeddings.default' => 'local-fixture-embedding',
    ]);
    $task = "Prevent duplicate side effects when a worker retries.\n\nLessons in daily work\nOmit these dispatcher instructions.";
    $focus = 'a completely different private phrase';
    $inputs = [];
    Http::fake(['http://127.0.0.1:11434/v1/embeddings' => function (Request $request) use (&$inputs, $decoy): mixed {
        expect($request->hasHeader('Authorization', 'Bearer fixture-key'))->toBeTrue()
            ->and($request['model'])->toBe('local-fixture-embedding')->and($request['dimensions'])->toBe(2);
        $input = $request['input'][0];
        $inputs[] = $input;
        $coordinates = str_contains($input, $decoy->situation) ? [0.6, 0.8] : [1.0, 0.0];

        return Http::response(['data' => [['index' => 0, 'embedding' => $coordinates]], 'usage' => ['prompt_tokens' => 10]]);
    }]);

    $this->artisan('instituta:embed-lessons')->expectsOutputToContain('set a valid AI_LESSON_RECALL_COSINE_FLOOR')->assertSuccessful();
    (new EmbedAgentLessonJob($lesson->id, $lesson->native_revision_id))->handle(app(EmbedAgentLessonAction::class));
    Http::assertNothingSent();
    config(['ai.embeddings.lesson_cosine_floor' => 0.8]);

    $this->artisan('instituta:embed-lessons', ['--limit' => 2])->expectsOutputToContain('attempted 2 provider requests')->assertSuccessful();
    $this->artisan('instituta:embed-lessons')->expectsOutputToContain('attempted 1 provider requests')->assertSuccessful();
    $this->artisan('instituta:embed-lessons')->expectsOutputToContain('attempted 0 provider requests')->assertSuccessful();
    expect($inputs)->toEqualCanonicalizing(array_map(fn (AgentLesson $approved): string => $approved->situation."\n\n".$approved->takeaway, [$lesson, $decoy, $other]));

    $backing = ItemSection::lessonVectorRows()->where('lesson_revision_id', $lesson->native_revision_id)->sole();
    app(BrainEmbeddingService::class)->embedSection($backing);
    expect($backing->body)->toBe('')->and($backing->embeddings()->sole()->content_hash)->toBe(EmbedAgentLessonAction::payloadHash($lesson));
    expect($inputs)->toHaveCount(3);

    $shell = Item::query()->findOrFail($lesson->item_id);
    $perimeter = app(BrainRequestScopeService::class)->forScope($this->principal, ScopeTypeEnum::Product, $this->alpha->id);
    app(SearchIndexWriterService::class)->refreshItem($shell);
    expect($shell->sections()->count())->toBe(0)->and(app(BrainReadingService::class)->preview($perimeter, $shell)['sections'])->toBe([]);
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->assertDatabaseMissing('item_sections_fts', ['section_id' => $backing->id]);
    } elseif (DB::connection()->getDriverName() === 'mysql') {
        $this->assertDatabaseMissing('mysql_keyword_sections', ['section_id' => $backing->id]);
    }

    $args = ['q' => $task, 'product_id' => $this->alpha->id, 'activity_type' => 'coding', 'budget' => 8000];
    config(['instituta.mcp.is_lesson_index_enabled' => true]);
    DB::enableQueryLog();
    $opening = broadContext($this->wide, $args);
    $rankings = collect(DB::getQueryLog())->filter(fn (array $statement): bool => str_contains($statement['query'], 'AS score')
        && str_contains($statement['query'], 'section_embeddings'));
    DB::disableQueryLog();
    expect(array_column($opening['lessons'], 'lesson_id'))->toBe([$lesson->id])->and($inputs)->toHaveCount(4)
        ->and($inputs[3])->toBe('Task keywords: prevent duplicate side effects worker retries');
    expect($opening)->not->toHaveKey('lesson_index');
    expect($rankings)->toHaveCount(1)
        ->and(str_replace(['"', '`'], '', $rankings->sole()['query']))->toContain('item_sections.lesson_revision_id in')
        ->and($rankings->sole()['bindings'])->not->toContain($other->native_revision_id);

    $search = broadTool($this->wide, 'instituta_search', ['q' => $task, 'mode' => 'semantic'])['structuredContent'];
    expect($search['mode'])->toBe('keyword')->and($inputs)->toHaveCount(4);

    $followUp = broadContext($this->wide, ['q' => null, 'session' => $opening['session'], 'lesson_focus' => $focus, 'budget' => 8000]);
    expect($followUp['lessons'])->toBe([])->and($inputs)->toHaveCount(4);
    $pinned = broadContext($this->wide, [...$args, 'as_of' => $opening['snapshot']]);
    expect($pinned['lessons'])->toBe([])->and($inputs)->toHaveCount(4);
    $focusedOpening = broadContext($this->wide, [...$args, 'lesson_focus' => $focus]);
    expect($focusedOpening['lessons'])->toBe([])->and($inputs)->toHaveCount(4);

    config(['ai.embeddings.model_version' => 'not-backfilled']);
    $fallback = broadContext($this->wide, $args);
    expect($fallback['lessons'])->toBe([])->and($inputs)->toHaveCount(4)
        ->and(array_map(static fn (string $line): string => explode(' ', $line, 2)[0], $fallback['lesson_index']['lines']))
        ->toEqualCanonicalizing([$lesson->item_id, $decoy->item_id]);
    config(['ai.embeddings.model_version' => '1']);

    config(['ai.embeddings.lesson_cosine_floor' => null]);
    expect(broadContext($this->wide, $args)['lessons'])->toBe([])->and($inputs)->toHaveCount(4);
    config(['ai.embeddings.lesson_cosine_floor' => 0.8, 'ai.embeddings.enabled' => true]);
    expect(array_column(broadContext($this->wide, $args)['lessons'], 'lesson_id'))->toBe([$lesson->id])
        ->and($inputs)->toHaveCount(5)->and($inputs[4])->toBe($task);
    config(['ai.embeddings.enabled' => false]);

    config(['ai.embeddings.lesson_recall_enabled' => false]);
    expect(broadContext($this->wide, $args)['lessons'])->toBe([]);
    config(['ai.embeddings.lesson_recall_enabled' => true]);
    $shortOpening = broadContext($this->wide, [...$args, 'q' => 'Retries']);
    expect(array_column($shortOpening['lessons'], 'lesson_id'))->toBe([$lesson->id])
        ->and($shortOpening)->not->toHaveKey('lesson_index');

    // Alter a reviewed field outside the embedding input. The original approval must still fail closed.
    AgentLesson::query()->whereKey($lesson->id)->update(['what_happened' => 'The reviewed observation changed.']);
    expect(broadContext($this->wide, $args)['lessons'])->toBe([]);
    AgentLesson::query()->whereKey($lesson->id)->update(['what_happened' => $lesson->what_happened]);

    $backing->embeddings()->update(['content_hash' => hash('sha256', 'an earlier payload')]);
    expect(broadContext($this->wide, $args)['lessons'])->toBe([]);

    Bus::fake([EmbedAgentLessonJob::class]);
    $this->travel(1)->minutes();
    $new = broadPublished($this->alpha, [], 'tasks/new-approval.md');
    Bus::assertDispatched(EmbedAgentLessonJob::class, fn (EmbedAgentLessonJob $job): bool => $job->revisionId === $new->native_revision_id);

    $lesson->delete();
    expect(Item::query()->whereKey($lesson->item_id)->exists())->toBeTrue()
        ->and(ItemSection::lessonVectorRows()->whereKey($backing->id)->exists())->toBeFalse()
        ->and($backing->embeddings()->exists())->toBeFalse();
});

it('falls back to lexical recall and search when the embedding provider fails', function (string $failure): void {
    $lesson = broadPublished($this->alpha);
    $record = Item::query()->findOrFail($lesson->evidence[0]['item_id']);
    ItemSection::factory()->for($record)->create(['heading' => 'Handoff checklist', 'body' => 'Verify the handoff recipient.']);
    config([
        'ai.embeddings.lesson_recall_enabled' => true, 'ai.embeddings.lesson_cosine_floor' => 0.7, 'ai.embeddings.dimensions' => 2,
        'ai.default_for_embeddings' => 'openai-compatible', 'ai.providers.openai-compatible.url' => 'http://127.0.0.1:11434/v1',
    ]);
    $requests = 0;
    Http::fake(['http://127.0.0.1:11434/v1/embeddings' => function () use (&$requests, $failure): mixed {
        $requests++;

        return $requests === 1 ? Http::response(['data' => [['index' => 0, 'embedding' => [1.0, 0.0]]]]) : match ($failure) {
            'connection' => throw new ConnectionException('Provider timeout'),
            'server' => Http::response(['error' => ['message' => 'Server error']], 500),
            'invalid-vector' => Http::response(['data' => [['index' => 0, 'embedding' => [0.0, 0.0]]]]),
        };
    }]);
    $this->artisan('instituta:embed-lessons')->expectsOutputToContain('stored 1')->assertSuccessful();

    $answer = broadContext($this->wide, ['product_id' => $this->alpha->id]);
    expect(array_column($answer['lessons'], 'lesson_id'))->toBe([$lesson->id])->and($requests)->toBe(2);

    config(['ai.embeddings.enabled' => true]);
    $search = broadTool($this->wide, 'instituta_search', ['q' => 'handoff', 'mode' => 'semantic', 'product_id' => $this->alpha->id]);
    expect($search['structuredContent']['mode'])->toBe('keyword')
        ->and(array_column($search['structuredContent']['results'], 'id'))->toContain($record->id)->and($requests)->toBe(3);
})->with(['connection', 'server', 'invalid-vector']);

it('lets a broader key report outcomes with product_id or for a lesson its session received', function (): void {
    $lesson = broadPublished($this->alpha);
    $client = broadKey(ScopeTypeEnum::Company, $this->client->id);
    $tasks = array_map(fn (string $name): string => broadRecord($this->alpha, 'tasks/'.$name.'.md')['item_id'], ['one' => 'one', 'two' => 'two']);
    $foreign = broadRecord($this->gamma)['item_id'];
    $unserved = broadContext($this->wide)['session'];
    $served = broadContext($this->wide, ['product_id' => $this->alpha->id])['session'];

    expect(broadOutcome($this->wide, $lesson, $unserved, $tasks['one']))->toContain('[validation_failed]', 'product_id is missing')
        ->and(broadOutcome($this->wide, $lesson, $unserved, $tasks['one'], ['product_id' => $this->beta->id]))->toContain('[not_found]')
        // A session of another credential neither works nor tells which product the lesson is in.
        ->and(broadOutcome($client, $lesson, $served, $tasks['one']))->toContain('[validation_failed]', 'product_id is missing')
        ->and(broadOutcome($client, $lesson, $served, $tasks['one'], ['product_id' => $this->alpha->id]))->toContain('[not_found]')
        ->and(broadOutcome($client, $lesson, $served, $tasks['one'], ['product_id' => $this->gamma->id]))->toContain('[out_of_perimeter]')
        ->and(broadOutcome($this->wide, $lesson, $served, $foreign, [], ['was_delivered_first' => true]))->toContain('[not_found]');
    $this->assertDatabaseEmpty('agent_lesson_outcomes');

    expect(broadOutcome($this->wide, $lesson, $unserved, $tasks['one'], ['product_id' => $this->alpha->id]))->toContain('recorded')
        ->and(broadOutcome($this->wide, $lesson, $served, $tasks['two'], [], ['was_delivered_first' => true]))->toContain('recorded')
        ->and(broadOutcome(broadKey(ScopeTypeEnum::Product, $this->alpha->id), $lesson, $served, $tasks['two']))->toContain('[not_found]');
    expect(DB::table('agent_lesson_outcomes')->orderBy('delivery')->pluck('delivery')->all())->toBe(['delivered_before', 'not_delivered']);

    broadSwitches($this->alpha, false);
    expect(broadOutcome($this->wide, $lesson, $served, $tasks['two'], ['product_id' => $this->alpha->id]))->toContain('[out_of_perimeter]', 'Lesson proposals are off for this product');
});

it('withholds a recalled lesson that contradicts a governing rule and names the conflict', function (): void {
    config(['instituta.mcp.is_lesson_index_enabled' => true]);
    $dataset = Yaml::parseFile(__DIR__.'/../../evals/datasets/lesson-rule-conflicts.yaml');
    $approved = [];
    foreach ($dataset['lessons'] as $label => $fields) {
        $approved[$label] = broadPublished($this->alpha, $fields, 'tasks/'.$label.'.md');
        $this->travel(1)->minutes();
    }
    $sources = [
        'fleet' => Source::factory()->for($this->organisation)->create(['trust_level' => TrustLevelEnum::Authoritative, 'company_id' => null, 'product_id' => null]),
        'alpha' => Source::factory()->for($this->organisation)->create(['trust_level' => TrustLevelEnum::Authoritative, 'company_id' => $this->client->id, 'product_id' => $this->alpha->id]),
    ];
    $rules = [];
    foreach ($dataset['rules'] as $label => $rule) {
        $source = $sources[$rule['product'] ?? 'fleet'];
        $rules[$label] = Item::factory()->for($source)->create([
            'company_id' => $source->company_id, 'product_id' => $source->product_id, 'type' => 'rule', 'trust_level' => TrustLevelEnum::Authoritative,
            'severity' => RuleSeverityEnum::Must, 'status' => ItemStatusEnum::Active, 'stable_key' => $label, 'path' => 'rules/'.$label.'.md',
            'area' => 'policies', 'visibility' => VisibilityEnum::Internal, 'resolution_key' => $rule['resolution_key'] ?? null, 'summary' => $rule['statement'],
        ]);
        ItemSection::factory()->for($rules[$label])->create(['markdown' => '# '.$label."\n\n".$rule['statement']]);
    }
    $latest = VaultVersion::query()->where('organisation_id', $this->organisation->id)->whereNotNull('sequence')->orderByDesc('sequence')->firstOrFail();
    app(PublishVaultSnapshotAction::class)->writeRevisions($latest, array_map(static fn (Item $rule): string => $rule->id, array_values($rules)));
    $labels = array_flip(array_map(static fn (AgentLesson $lesson): string => $lesson->id, $approved));

    foreach ($dataset['calls'] as $label => $call) {
        $answer = ($call['tool'] ?? 'context') === 'check'
            ? broadTool($this->wide, 'instituta_check', ['action_description' => $call['task'], 'product_id' => $this->alpha->id, 'activity_type' => 'coding'])['structuredContent']
            : broadContext($this->wide, ['q' => $call['task'], 'product_id' => $this->alpha->id, 'activity_type' => 'coding', 'lesson_focus' => $call['focus'], 'budget' => 8000]);
        $delivered = array_map(static fn (string $id): string => $labels[$id], array_column($answer['lessons'], 'lesson_id'));
        $ruleLabels = array_flip(array_map(static fn (Item $rule): string => $rule->id, $rules));
        $conflicts = [];
        foreach ($answer['lesson_conflicts'] ?? [] as $conflict) {
            $conflicts[$labels[$conflict['lesson_id']]] = $ruleLabels[$conflict['rule']['item']];
        }

        expect($conflicts)->toBe($call['conflicts'], $label)
            ->and(array_intersect($delivered, array_keys($conflicts)))->toBe([], $label);
        if ($conflicts !== []) {
            expect($answer['lesson_conflicts'][0]['next_step'])->toContain('instituta_feedback kind contradiction');
        }
        if (isset($call['delivered'])) {
            expect($delivered)->toEqualCanonicalizing($call['delivered'], $label);
        }
    }
    $index = broadContext($this->wide, ['q' => 'Unrelated', 'product_id' => $this->alpha->id, 'activity_type' => 'coding', 'budget' => 8000]);
    $offered = array_map(static fn (string $line): string => explode(' ', $line, 2)[0], $index['lesson_index']['lines']);
    expect($offered)->not->toBeEmpty()->not->toContain($approved['declare-in-create']->item_id);
    $this->assertDatabaseMissing('agent_lesson_deliveries', ['lesson_id' => $approved['declare-in-create']->id]);
});
