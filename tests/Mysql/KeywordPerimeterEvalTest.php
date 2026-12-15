<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Source;
use Illuminate\Support\Facades\DB;

it('keeps the complete MySQL MCP result stable when hidden matches exceed the shortlist', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This eval requires committed MySQL full-text rows.');
    }

    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false]);
    $organisation = Organisation::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    $source = Source::factory()->create(['organisation_id' => $organisation->id]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);
    $credential = app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'scope-invariance eval',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $organisation->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Internal,
    );
    $primary = Item::factory()->for($source)->create(['title' => 'Prismatic reactor']);
    $secondary = Item::factory()->for($source)->create(['title' => 'Workshop record']);
    ItemSection::factory()->for($primary)->create(['body' => 'Prismatic, — reactor calibration.', 'token_estimate' => 80]);
    ItemSection::factory()->for($secondary)->create(['body' => 'Prismatic equipment log.', 'token_estimate' => 70]);

    $request = fn () => $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'instituta_search', 'arguments' => ['q' => 'prismatic reactor', 'mode' => 'keyword']],
    ], [
        'Authorization' => 'Bearer '.$credential['plain'],
        'Accept' => 'application/json, text/event-stream',
    ])->assertOk()->assertJsonPath('result.isError', false);

    DB::connection()->enableQueryLog();
    try {
        $before = $request()->json('result.structuredContent.results');
        $ranking = collect(DB::connection()->getQueryLog())->first(fn (array $entry): bool => str_contains($entry['query'], 'MATCH(mysql_keyword_sections.words)'));
    } finally {
        DB::connection()->disableQueryLog();
        DB::connection()->flushQueryLog();
    }
    expect(array_column($before, 'id'))->toBe([$primary->id, $secondary->id]);
    expect($ranking)->not->toBeNull();
    $plan = DB::selectOne('EXPLAIN FORMAT=TREE '.$ranking['query'], $ranking['bindings']);
    expect($plan->EXPLAIN)->toContain('Full-text index search');

    $hidden = Item::factory()->for($source)->restricted()->create(['title' => 'Private prismatic reactor']);
    ItemSection::factory()->for($hidden)->count(270)->sequence(fn ($sequence): array => [
        'anchor' => 'hidden-'.$sequence->index,
        'heading' => 'Prismatic reactor',
        'body' => 'Hidden prismatic reactor canary.',
        'token_estimate' => 5,
    ])->create();

    expect($request()->json('result.structuredContent.results'))->toBe($before);
});
