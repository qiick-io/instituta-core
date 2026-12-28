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
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\Ai\AssistantSourceService;
use App\Services\SessionPerimeterService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Request;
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
