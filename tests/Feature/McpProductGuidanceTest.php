<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Actions\ResetLegacySourceSharingAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Company;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Source;
use App\Models\User;
use App\Services\AgentLessonService;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Enums\ProtocolVersion;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;

/** An agent learns from the answers alone which products it can use and what its credential is missing. */
beforeEach(function (): void {
    skipUnlessKeywordSearchSupported();
    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false]);
    $this->organisation = Organisation::factory()->create(['native_publish_mode' => 'direct']);
    $this->client = Company::factory()->for($this->organisation)->create();
    $this->otherClient = Company::factory()->for($this->organisation)->create();
    $this->product = Product::factory()->for($this->client)->create(['slug' => 'alpha', 'name' => 'Alpha']);
    $this->sibling = Product::factory()->for($this->client)->create(['slug' => 'beta', 'name' => 'Beta']);
    $this->foreign = Product::factory()->for($this->otherClient)->create(['slug' => 'gamma', 'name' => 'Gamma']);
    $this->owner = User::factory()->create();
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $this->native = app(ProvisionNativeSourceAction::class)->execute($this->product, $this->owner);
});

/** @param list<string> $paths @param list<string> $scopes */
function guidanceKey(ScopeTypeEnum $type, string $id, array $paths = [], array $scopes = ['brain:read', 'brain:write'], RoleEnum $role = RoleEnum::Member): string
{
    return app(CreateApiKeyAction::class)->execute(
        principal: test()->principal, name: 'agent', scopeType: $type, scopeId: $id, role: $role,
        maxVisibility: VisibilityEnum::Internal, scopes: $scopes, createdBy: test()->owner, pathPrefixes: $paths,
    )['plain'];
}

/** @param array<string, mixed> $parameters */
function guidanceCall(string $key, string $method, array $parameters): TestResponse
{
    return test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $parameters], [
        'Authorization' => 'Bearer '.$key, 'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
    ])->assertOk();
}

/** @param array<string, mixed> $arguments */
function guidanceTool(string $key, string $tool, array $arguments): TestResponse
{
    return guidanceCall($key, 'tools/call', ['name' => $tool, 'arguments' => $arguments]);
}

/** @return array<string, mixed> */
function guidanceMe(string $key): array
{
    return json_decode(guidanceCall($key, 'resources/read', ['uri' => 'instituta://me'])->json('result.contents.0.text'), true, flags: JSON_THROW_ON_ERROR);
}

/** @return list<string> The products a context call accepts. */
function guidanceAccepted(string $key): array
{
    return array_values(array_filter(['alpha', 'beta', 'gamma'], fn (string $slug): bool => guidanceTool($key, 'instituta_context', [
        'q' => 'handbook', 'product_id' => Product::query()->where('slug', $slug)->value('id'),
    ])->json('result.isError') === false));
}

function guidanceShare(string $path = 'rules/handbook.md', bool $isShared = true): void
{
    $source = Source::factory()->create([
        'organisation_id' => test()->organisation->id, 'company_id' => test()->otherClient->id, 'product_id' => null,
        'scope_type' => ScopeTypeEnum::Company, 'is_shared' => $isShared,
    ]);
    Setting::query()->firstOrCreate(ResetLegacySourceSharingAction::marker(), ['value' => true]);
    Item::factory()->create([
        'source_id' => $source->id, 'organisation_id' => test()->organisation->id, 'company_id' => test()->otherClient->id,
        'product_id' => null, 'path' => $path, 'title' => 'Handbook',
    ]);
}

/** @param array<string, mixed> $overrides @return array<string, mixed> */
function guidanceLesson(array $overrides = []): array
{
    return [
        'kind' => 'lesson', 'activity_type' => 'coding', 'outcome_kind' => 'mistake',
        'situation' => 'Changing a shared query.', 'what_happened' => 'One caller was missed and its check failed.',
        'takeaway' => 'List the callers of a shared query before the change.',
        'scope' => ['product_id' => test()->product->id],
        'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'),
        ...$overrides,
    ];
}

function guidanceCapture(bool $isOn = true): void
{
    app(SettingsContract::class)->set([AgentLessonService::CAPTURE_ENABLED => $isOn], ScopeRef::of('product', test()->product->id, test()->organisation->id));
}

it('lists exactly the products that context accepts, at every scope', function (string $scope, array $paths, array $expected): void {
    [$type, $id] = match ($scope) {
        'organisation' => [ScopeTypeEnum::Organisation, $this->organisation->id],
        'client' => [ScopeTypeEnum::Company, $this->client->id],
        'other client' => [ScopeTypeEnum::Company, $this->otherClient->id],
        'product' => [ScopeTypeEnum::Product, $this->product->id],
    };
    $key = guidanceKey($type, $id, $paths);

    expect(array_column(guidanceMe($key)['products'], 'slug'))->toBe($expected)
        ->and(guidanceAccepted($key))->toBe($expected);
})->with([
    'organisation' => ['organisation', [], ['alpha', 'beta', 'gamma']],
    'client' => ['client', [], ['alpha', 'beta']],
    'other client' => ['other client', [], ['gamma']],
    'product' => ['product', [], ['alpha']],
    'product limited to a folder' => ['product', ['rules'], ['alpha']],
    'client limited to a folder without content' => ['client', ['rules'], []],
]);

it('selects a product for a limited key only through content that is shared and inside its limits', function (): void {
    guidanceShare(isShared: false);
    $limited = guidanceKey(ScopeTypeEnum::Company, $this->client->id, ['rules']);
    $elsewhere = guidanceKey(ScopeTypeEnum::Company, $this->client->id, ['notes']);
    $organisation = guidanceKey(ScopeTypeEnum::Organisation, $this->organisation->id, ['rules']);
    expect(guidanceMe($limited)['products'])->toBe([])
        ->and(array_column(guidanceMe($organisation)['products'], 'slug'))->toBe(['gamma']);

    Source::query()->where('company_id', $this->otherClient->id)->update(['is_shared' => true]);
    $this->sibling->update(['inherits_from_parent' => false]);

    expect(array_column(guidanceMe($limited)['products'], 'slug'))->toBe(['alpha'])
        ->and(guidanceAccepted($limited))->toBe(['alpha'])
        ->and(guidanceMe($elsewhere)['products'])->toBe([])
        ->and(guidanceAccepted($elsewhere))->toBe([])
        ->and(array_column(guidanceMe($organisation)['products'], 'slug'))->toBe(['alpha', 'gamma']);
});

it('explains a refused product without telling an unknown one from another client\'s', function (): void {
    $refusals = fn (string $key): array => array_unique(array_map(
        fn (string $selector): string => (string) guidanceTool($key, 'instituta_context', ['q' => 'handbook', 'product_id' => $selector])
            ->assertJsonPath('result.isError', true)->json('result.content.0.text'),
        [$this->foreign->id, '01a2a20e-0000-7000-8000-000000000000', 'gamma'],
    ));

    $client = $refusals(guidanceKey(ScopeTypeEnum::Company, $this->client->id));
    expect($client)->toHaveCount(1)
        ->and($client[0])->toContain('[validation_failed]', 'This connection sees 2: alpha '.$this->product->id.', beta '.$this->sibling->id, 'ask the person')
        ->not->toContain('gamma', $this->foreign->id);

    $product = $refusals(guidanceKey(ScopeTypeEnum::Product, $this->product->id));
    expect($product)->toHaveCount(1)->and($product[0])->toContain('covers only product '.$this->product->id);

    $empty = Company::factory()->for($this->organisation)->create();
    $key = guidanceKey(ScopeTypeEnum::Company, $empty->id);
    expect($refusals($key))->toHaveCount(1)->each->toContain('sees no product in client '.$empty->id, 'scoped to the organisation')
        ->and(guidanceMe($key)['limits'][0])->toMatchArray(['topic' => 'products']);
});

it('says in the identity what the credential cannot do and what to ask for', function (): void {
    $topics = fn (string $key): array => array_column(guidanceMe($key)['limits'], 'message', 'topic');

    $reader = $topics(guidanceKey(ScopeTypeEnum::Product, $this->product->id, scopes: ['brain:read'], role: RoleEnum::Guest));
    expect(array_keys($reader))->toBe(['propose'])->and($reader['propose'])->toContain('brain:write', 'reconnect the app');

    expect($topics(guidanceKey(ScopeTypeEnum::Organisation, $this->organisation->id))['lessons'])->toContain('covers the organisation', 'product_id', 'alpha '.$this->product->id.' (ready)')
        ->and($topics(guidanceKey(ScopeTypeEnum::Product, $this->product->id, ['notes']))['lessons'])->toContain('agent-lessons');

    $writer = guidanceKey(ScopeTypeEnum::Product, $this->product->id);
    expect($topics($writer))->toBe([]);
    guidanceCapture(false);
    expect($topics($writer)['lessons'])->toContain('Settings → Agent lessons');
    guidanceCapture();
    expect($topics($writer))->toBe([]);
});

it('names the first thing that blocks a lesson', function (): void {
    $refusal = fn (string $key, array $overrides = []): string => (string) guidanceTool($key, 'instituta_propose', guidanceLesson($overrides))
        ->assertJsonPath('result.isError', true)->json('result.content.0.text');
    $wide = guidanceKey(ScopeTypeEnum::Company, $this->client->id);
    $writer = guidanceKey(ScopeTypeEnum::Product, $this->product->id);
    guidanceCapture();

    // The product is reported before the missing evidence.
    expect($refusal($wide, ['scope' => null]))->toContain('[validation_failed]', 'product_id is missing', 'covers a client')
        ->and($refusal($wide))->toContain('[validation_failed]', 'evidence', 'same product_id')
        ->and($refusal($writer))->toContain('[validation_failed]', 'evidence', 'item.citation.revision_id', 'action create, target native')
        ->and($refusal($writer, ['activity_type' => 'gardening']))->toContain('Use one of: support, coding')->not->toContain('gardening')
        ->and($refusal($writer, ['pull_request' => 'private-value']))->toContain('accepts only these fields')->not->toContain('private-value', 'pull_request');
    $this->assertDatabaseEmpty('proposals');
});

it('lets an agent record a task and cite it as evidence by following the refusal', function (): void {
    guidanceCapture();
    $key = guidanceKey(ScopeTypeEnum::Product, $this->product->id);

    $record = guidanceTool($key, 'instituta_propose', [
        'action' => 'create', 'target' => 'native', 'title' => 'Shared query change', 'path' => 'tasks/shared-query.md',
        'body' => "# Shared query change\n\nOne caller of the shared query was missed.",
    ])->assertJsonPath('result.structuredContent.status', 'applied')->json('result.structuredContent');
    $item = guidanceTool($key, 'instituta_read', ['id' => $record['stable_key']])->assertJsonPath('result.isError', false)->json('result.structuredContent.item');
    expect($item['citation']['revision_id'])->toBe($record['revision_id']);

    guidanceTool($key, 'instituta_propose', guidanceLesson(['evidence' => [['item_id' => $item['id'], 'revision_id' => $record['revision_id']]]]))
        ->assertJsonPath('result.isError', false)->assertJsonPath('result.structuredContent.status', 'open');
});
