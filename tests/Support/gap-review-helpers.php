<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\User;
use App\Services\SessionPerimeterService;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Enums\ProtocolVersion;
use Tests\Support\McpOutputSchemaAssertions;

/** Shared by the tests of the owners' review tools. They expect organisation, owner, principal, plain and terms on the test case. */

/** @param list<string>|null $scopes */
/** @param array<string, mixed> $overrides */
function gapKey(?User $creator = null, ?array $scopes = null, array $overrides = []): string
{
    $creator ??= test()->owner;

    return app(CreateApiKeyAction::class)->execute(...[
        'principal' => $creator->principals()->where('organisation_id', test()->organisation->id)->firstOrFail(),
        'name' => 'gap agent',
        'scopeType' => ScopeTypeEnum::Organisation,
        'scopeId' => test()->organisation->id,
        'role' => RoleEnum::Owner,
        'maxVisibility' => VisibilityEnum::Internal,
        'scopes' => $scopes ?? ['brain:read', 'brain:write', 'brain-publish:write', 'brain-review:write'],
        'createdBy' => $creator,
        ...$overrides,
    ])['plain'];
}

/** @param array<string, mixed> $parameters @param array<string, string> $headers */
function gapMcp(string $method, array $parameters = [], ?string $key = null, array $headers = []): TestResponse
{
    return test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $parameters], [
        'Authorization' => 'Bearer '.($key ?? test()->plain),
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
        ...$headers,
    ])->assertOk();
}

/** @param array<string, mixed> $arguments @param array<string, string> $headers @return array<string, mixed> */
function gapTool(string $tool, array $arguments = [], ?string $key = null, array $headers = []): array
{
    $response = gapMcp('tools/call', ['name' => $tool, 'arguments' => $arguments === [] ? new stdClass : $arguments], $key, $headers);
    expect($response->json('result.isError'))->toBeFalse((string) $response->json('result.content.0.text'));
    McpOutputSchemaAssertions::fromDiscovery(gapMcp('tools/list', key: $key))->assertOutput($tool, $response);

    return $response->json('result.structuredContent');
}

/** @param array<string, mixed> $arguments @param array<string, string> $headers */
function gapError(string $tool, array $arguments = [], ?string $key = null, array $headers = []): string
{
    $response = gapMcp('tools/call', ['name' => $tool, 'arguments' => $arguments === [] ? new stdClass : $arguments], $key, $headers);
    expect($response->json('result.isError'))->toBeTrue();

    return (string) $response->json('result.content.0.text');
}

/** Publishes a native document through the ordinary tool. @param array<string, mixed> $overrides */
function gapDocument(string $path, string $body, array $overrides = [], ?string $key = null, bool $isReference = false): Item
{
    gapMcp('tools/call', ['name' => 'instituta_propose', 'arguments' => [
        'action' => 'create', 'target' => 'native', 'title' => Str::headline(basename($path, '.md')), 'path' => $path, 'body' => $body, ...$overrides,
    ]], $key)->assertJsonPath('result.structuredContent.status', 'applied');

    $item = Item::query()->where('path', $path)->latest('id')->firstOrFail();
    if ($isReference) {
        $item->source()->update(['trust_level' => 'reference', 'maximum_trust_level' => 'reference']);
        $item->forceFill(['trust_level' => 'reference'])->save();
    }

    return $item;
}

/** @param array<string, mixed> $attributes */
function openGap(string $summary, array $attributes = []): GapReport
{
    return GapReport::query()->create([
        'organisation_id' => test()->organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => test()->organisation->id,
        'kind' => GapReportKindEnum::Missing,
        'status' => GapReportStatusEnum::Open,
        'summary' => $summary,
        'reported_by_principal_id' => test()->principal->id,
        ...$attributes,
    ]);
}

/** @return array{item: string, stable_key: string, path: string, title: string, anchor: null} */
function gapRelated(Item $item): array
{
    return ['item' => $item->id, 'stable_key' => $item->stable_key, 'path' => $item->path, 'title' => $item->title, 'anchor' => null];
}

/** @param array<string, mixed> $overrides @return array<string, string> */
function gapCitation(Item $item, string $quote, array $overrides = []): array
{
    $section = $item->sections()->get()->firstOrFail(fn (ItemSection $section): bool => str_contains((string) $section->markdown, $quote));

    return ['item_id' => $item->id, 'anchor' => $section->anchor, 'section_hash' => ItemSection::hashOf($section->markdown), 'quote' => $quote, ...$overrides];
}

/** @param array<string, mixed> $overrides @return array<string, mixed> */
function gapDraft(GapReport $gapReport, array $overrides = []): array
{
    return [
        'gap_ids' => [$gapReport->id],
        'outcome' => 'draft',
        'change' => ['action' => 'create', 'title' => 'Refund period', 'path' => 'faq/refunds.md', 'body' => "# Refund period\n\nRefunds are possible for 30 days after delivery."],
        'citations' => [gapCitation(test()->terms, 'within 30 days of delivery')],
        ...$overrides,
    ];
}

function gapReviewer(?User $user = null): User
{
    $user ??= tap(User::factory()->create(), fn (User $reviewer) => app(GrantOrganisationAccessAction::class)->execute($reviewer, test()->organisation, RoleEnum::Owner));
    test()->actingAs($user)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'organisation',
        SessionPerimeterService::SESSION_SCOPE_ID => test()->organisation->id,
    ]);

    return $user;
}
