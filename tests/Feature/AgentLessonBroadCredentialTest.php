<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\AgentLessonSignalEnum;
use App\Models\AgentLesson;
use App\Models\Company;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\AgentLessonDraftIntakeService;
use App\Services\AgentLessonService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\BrainRequestScopeService;
use App\Services\SessionPerimeterService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;
use Tests\Support\LessonEvidenceFixture;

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
        AgentLessonService::CAPTURE_ENABLED => $isOn, AgentLessonSignalEnum::UserCorrection->settingKey() => $isOn,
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
function broadMcp(string $key, string $method, array $parameters): TestResponse
{
    return test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $parameters], [
        'Authorization' => 'Bearer '.$key, 'Accept' => 'application/json, text/event-stream',
    ])->assertOk();
}

/** @param array<string, mixed> $arguments @return array<string, mixed> */
function broadTool(string $key, string $tool, array $arguments): array
{
    return broadMcp($key, 'tools/call', ['name' => $tool, 'arguments' => $arguments])->json('result');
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

/** @return array<string, string> */
function broadLimits(string $key): array
{
    $me = json_decode(broadMcp($key, 'resources/read', ['uri' => 'instituta://me'])->json('result.contents.0.text'), true, flags: JSON_THROW_ON_ERROR);

    return array_column($me['limits'], 'message', 'topic');
}

it('lets one organisation key record and propose lessons for two products', function (): void {
    // A context session needs a published vault.
    broadRecord($this->alpha, 'help/shared-queries.md');
    foreach ([$this->alpha, $this->gamma] as $product) {
        $context = broadTool($this->wide, 'instituta_context', ['q' => 'Change a shared query', 'product_id' => $product->id])['structuredContent'];
        expect($context['agent_duties'])->toMatchArray(['propose_lesson_after' => ['user_correction'], 'limits' => ['drafts_per_day' => 3, 'open_drafts' => 5]])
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

it('counts the daily limit per product and per credential, and open drafts per issuer', function (): void {
    [$alpha, $beta] = [broadRecord($this->alpha), broadRecord($this->beta)];
    $second = broadKey(ScopeTypeEnum::Company, $this->client->id);
    $propose = fn (string $key, Product $product, array $record, int $number): string => broadTool($key, 'instituta_propose', broadLesson($record, ['product_id' => $product->id, 'takeaway' => 'Check condition '.$number.'.']))['content'][0]['text'];
    foreach (range(1, AgentLessonService::DEFAULT_DAILY_DRAFT_LIMIT) as $number) {
        expect($propose($this->wide, $this->alpha, $alpha, $number))->toContain('queued_for_review');
    }

    expect($propose($this->wide, $this->alpha, $alpha, 4))->toContain('[quota_exceeded]', 'This connection reached its limit of 3')
        ->and(broadLimits($this->wide)['lessons'])->toContain('alpha '.$this->alpha->id.' (limit for automatic drafts reached)', 'beta '.$this->beta->id.' (ready)')
        // The same credential in another product, and another credential in the same product.
        ->and($propose($this->wide, $this->beta, $beta, 1))->toContain('queued_for_review')
        ->and($propose($second, $this->alpha, $alpha, 5))->toContain('queued_for_review')
        ->and($propose($second, $this->alpha, $alpha, 6))->toContain('queued_for_review')
        ->and($propose($second, $this->alpha, $alpha, 7))->toContain('[quota_exceeded]', 'limit of '.AgentLessonDraftIntakeService::MAX_OPEN_PER_SUBMITTER.' open');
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
    $decide = function (User $user) use ($lesson): void {
        $principal = $user->principals()->sole();
        $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Product, $lesson->product_id);
        $hash = app(BrainPerimeterActorResolverService::class)->forRecipient($user, fn () => app(AgentLessonService::class)->review($lesson, $perimeter)['review_hash']);
        $this->actingAs($user)->withSession([
            SessionPerimeterService::SESSION_SCOPE_TYPE => 'product', SessionPerimeterService::SESSION_SCOPE_ID => $lesson->product_id,
        ])->patch(route('review.proposals.update', $lesson->proposal_id), ['status' => 'accepted', 'is_lesson_removing_check' => false, 'lesson_review_hash' => $hash]);
    };

    $decide($this->owner);
    expect(Proposal::query()->findOrFail($id)->status->value)->toBe('open');
    $decide($reviewer);
    expect(Proposal::query()->findOrFail($id)->status->value)->toBe('accepted');
});

it('stops covering a product that moved to another client', function (): void {
    $key = broadKey(ScopeTypeEnum::Company, $this->client->id);
    $record = broadRecord($this->alpha);
    DB::table('products')->where('id', $this->alpha->id)->update(['company_id' => $this->gamma->company_id]);

    expect(broadTool($key, 'instituta_propose', broadLesson($record, ['product_id' => $this->alpha->id]))['content'][0]['text'])->toContain('[out_of_perimeter]');
});
