<?php

declare(strict_types=1);

use App\Ai\Agents\AppAssistant;
use App\Ai\Tools\BrainContextTool;
use App\Ai\Tools\OutlineBrainItemTool;
use App\Ai\Tools\ReadBrainSectionTool;
use App\Ai\Tools\ResolveProductTool;
use App\Ai\Tools\SearchBrainTool;
use App\Ai\Tools\SimilarBrainSectionsTool;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\RoleEnum as AppRoleEnum;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\Ai\AssistantSourceService;
use App\Services\SessionPerimeterService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\Data\ToolCall;

/**
 * The assistant only reads (it has no tool that writes) and the sources under an answer come from
 * what its tools returned, never from the model's text. Never a real provider.
 */
beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    config(['ai.daily_prompt_limit' => 0, 'ai.daily_token_budget' => 0]);
    setAiAssistantEnabled(true);

    $this->organisation = Organisation::factory()->create();
    $this->user = assignOrganisationRole(User::factory()->create(), AppRoleEnum::Admin->value, $this->organisation->id);
    $this->source = Source::factory()->create(['organisation_id' => $this->organisation->id]);
    $this->item = Item::factory()->create(['organisation_id' => $this->organisation->id, 'source_id' => $this->source->id, 'title' => 'Brand colours', 'visibility' => VisibilityEnum::Internal]);
});

it('registers only the brain read tools with the assistant', function (): void {
    config(['ai.embeddings.enabled' => true]);
    $request = Request::create('/');
    $request->setUserResolver(fn (): User => $this->user);
    $request->setLaravelSession(app('session.store'));
    $this->actingAs($this->user);
    $perimeter = app(SessionPerimeterService::class)->requirePerimeter($request);

    $tools = array_map(static fn (object $tool): string => $tool::class, [...(new AppAssistant($perimeter->forAgent()))->tools()]);

    expect($tools)->toBe([
        BrainContextTool::class, SearchBrainTool::class, OutlineBrainItemTool::class,
        ReadBrainSectionTool::class, ResolveProductTool::class, SimilarBrainSectionsTool::class,
    ]);
});

it('runs no tool the assistant does not register, so a model cannot propose a change', function (): void {
    AppAssistant::fake([
        new ToolCall('call-1', 'ProposeBrainChangeTool', ['path' => 'rules/new.md', 'body' => '# New']),
        'Done.',
    ]);

    $content = $this->actingAs($this->user)->post(route('ai.chat'), ['message' => 'Add a rule.'])->streamedContent();

    expect($content)->toContain('"type":"error"')
        ->and(Proposal::query()->count())->toBe(0);
});

it('lists the sources the tools returned, linked to the brain, and not the paths the model wrote', function (): void {
    AppAssistant::fake([
        new ToolCall('call-1', 'OutlineBrainItemTool', ['item' => $this->item->id]),
        'Teal is primary, see rules/invented-by-the-model.md#colours.',
    ]);

    $content = $this->actingAs($this->user)->post(route('ai.chat'), ['message' => 'Which colour is primary?'])->streamedContent();

    preg_match('~^data: (\{"type":"sources".*\})$~m', $content, $match);
    $sources = json_decode($match[1] ?? '{}', true)['sources'] ?? null;
    expect($sources)->toHaveCount(1)
        ->and($sources[0]['path'])->toBe($this->item->path)
        ->and($sources[0]['url'])->toBe(route('explorer.show', ['item' => $this->item->id]))
        ->and($content)->not->toContain('"path":"rules/invented-by-the-model.md"');

    $conversationId = $this->actingAs($this->user)->getJson(route('ai.conversations.index'))->json('conversations.0.id');
    $messages = $this->actingAs($this->user)->getJson(route('ai.conversations.show', $conversationId))->assertOk()->json('messages');
    $answer = collect($messages)->firstWhere('role', 'assistant');
    expect($answer['sources'][0]['path'] ?? null)->toBe($this->item->path);
});

it('drops a citation the reader cannot see, even if a tool result names it', function (): void {
    $foreign = Organisation::factory()->create();
    $foreignSource = Source::factory()->create(['organisation_id' => $foreign->id]);
    $foreignItem = Item::factory()->create(['organisation_id' => $foreign->id, 'source_id' => $foreignSource->id, 'visibility' => VisibilityEnum::Internal]);

    $request = Request::create('/');
    $request->setUserResolver(fn (): User => $this->user);
    $request->setLaravelSession(app('session.store'));
    $this->actingAs($this->user);
    $perimeter = app(SessionPerimeterService::class)->requirePerimeter($request)->forAgent();

    $sources = app(AssistantSourceService::class)->fromToolResults($perimeter, [
        json_encode(['hits' => [['citation' => $foreignItem->citation('intro')], ['citation' => $this->item->citation('intro')]]]),
        'not json',
    ]);

    expect($sources)->toHaveCount(1)
        ->and($sources[0]['path'])->toBe($this->item->path)
        ->and($sources[0]['section'])->toBe('intro')
        ->and($sources[0]['url'])->toBe(route('explorer.show', ['item' => $this->item->id]).'#intro');
});

/** Streams one answer that read the item with the given tool call, and returns the conversation ID. */
function streamAnswerThatRead(object $test, ToolCall $call): string
{
    AppAssistant::fake([$call, 'Teal is primary.']);
    $test->actingAs($test->user)->post(route('ai.chat'), ['message' => 'Which colour is primary?'])->streamedContent();

    return (string) $test->actingAs($test->user)->getJson(route('ai.conversations.index'))->json('conversations.0.id');
}

it('keeps the assistant unavailable without a provider in the environment, whatever the switch says', function (?string $provider, string $credentialKey): void {
    config(['ai.assistant.provider' => $provider, $credentialKey => '']);
    AppAssistant::fake(['Never sent.']);

    $this->actingAs($this->user)->post(route('ai.chat'), ['message' => 'Hello?'])->assertServiceUnavailable();
    $this->actingAs($this->user)->getJson(route('ai.status'))->assertOk()->assertJsonPath('configured', false)->assertJsonPath('online', false);
    AppAssistant::assertNeverPrompted();
})->with([
    'no provider' => [null, 'ai.providers.openai-compatible.url'],
    'local provider without URL' => ['openai-compatible', 'ai.providers.openai-compatible.url'],
    'cloud provider without key' => ['anthropic', 'ai.providers.anthropic.key'],
    'unknown provider' => ['nonexistent', 'ai.providers.nonexistent.key'],
]);

it('keeps the assistant off with a configured provider while the switch is off', function (): void {
    config(['ai.assistant.provider' => 'anthropic', 'ai.providers.anthropic.key' => 'test-key']);
    setAiAssistantEnabled(false);

    $this->actingAs($this->user)->post(route('ai.chat'), ['message' => 'Hello?'])->assertServiceUnavailable();
});

it('hides a reopened answer and refuses to continue the chat once the reader lost access to what it read', function (): void {
    $conversationId = streamAnswerThatRead($this, new ToolCall('call-1', 'OutlineBrainItemTool', ['item' => $this->item->id]));
    $this->item->delete();

    $response = $this->actingAs($this->user)->getJson(route('ai.conversations.show', $conversationId))->assertOk();
    $answer = collect($response->json('messages'))->firstWhere('role', 'assistant');
    expect($answer['is_hidden'])->toBeTrue()
        ->and($answer['sources'])->toBe([])
        ->and($answer)->not->toHaveKey('steps')
        ->and($response->getContent())->not->toContain('Teal is primary')
        ->and($response->getContent())->not->toContain($this->item->path);

    $this->actingAs($this->user)->post(route('ai.chat'), ['message' => 'And now?', 'conversation_id' => $conversationId])->assertStatus(409);
    AppAssistant::assertNotPrompted('And now?');
});

it('never sends raw tool results to the browser, live or reopened', function (): void {
    $this->item->update(['title' => 'Unique outline marker']);
    AppAssistant::fake([new ToolCall('call-1', 'OutlineBrainItemTool', ['item' => $this->item->id]), 'Done.']);

    $content = $this->actingAs($this->user)->post(route('ai.chat'), ['message' => 'Outline?'])->streamedContent();
    expect($content)->toContain('"type":"tool_result"')->and($content)->not->toContain('"result":');

    $conversationId = $this->actingAs($this->user)->getJson(route('ai.conversations.index'))->json('conversations.0.id');
    $answer = collect($this->actingAs($this->user)->getJson(route('ai.conversations.show', $conversationId))->json('messages'))->firstWhere('role', 'assistant');
    expect($answer)->not->toHaveKey('steps')->and($answer['is_hidden'])->toBeFalse();
});

it('drops a source whose cited path the reader is not reading now, even with the same item key', function (): void {
    $conversationId = streamAnswerThatRead($this, new ToolCall('call-1', 'OutlineBrainItemTool', ['item' => $this->item->id]));
    $citedPath = $this->item->path;
    $this->item->update(['path' => 'moved/'.basename($citedPath)]);

    $response = $this->actingAs($this->user)->getJson(route('ai.conversations.show', $conversationId));
    $answer = collect($response->json('messages'))->firstWhere('role', 'assistant');

    expect($answer['sources'])->toBe([])
        ->and($answer['is_hidden'])->toBeTrue()
        ->and($response->getContent())->not->toContain($citedPath);
});

it('authorizes a cited native revision, not the current item', function (): void {
    $request = Request::create('/');
    $request->setUserResolver(fn (): User => $this->user);
    $request->setLaravelSession(app('session.store'));
    $this->actingAs($this->user);
    $perimeter = app(SessionPerimeterService::class)->requirePerimeter($request)->forAgent();
    $unknownRevision = (string) Str::uuid7();

    $sources = app(AssistantSourceService::class)->fromToolResults($perimeter, [
        json_encode(['citation' => [...$this->item->citation('intro'), 'revision_id' => $unknownRevision]]),
    ]);

    expect($sources)->toBe([]);
});

it('keeps the section of an exact section read, live and reopened', function (): void {
    $section = ItemSection::factory()->for($this->item)->create(['anchor' => 'colours/primary', 'heading' => 'Primary']);

    $conversationId = streamAnswerThatRead($this, new ToolCall('call-1', 'ReadBrainSectionTool', ['item' => $this->item->id, 'anchor' => $section->anchor]));

    $answer = collect($this->actingAs($this->user)->getJson(route('ai.conversations.show', $conversationId))->json('messages'))->firstWhere('role', 'assistant');
    expect($answer['sources'][0]['section'] ?? null)->toBe('colours/primary')
        ->and($answer['sources'][0]['url'])->toBe(route('explorer.show', ['item' => $this->item->id]).'#colours/primary');
});
