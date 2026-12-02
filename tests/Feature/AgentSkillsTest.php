<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Laravel\Mcp\Enums\ProtocolVersion;
use Qiick\Access\Testing\PerimeterConformanceService;
use Symfony\Component\Yaml\Yaml;

it('publishes authoritative, perimeter-scoped skills with verifiable resource digests', function (): void {
    config(['instituta.mcp.enabled' => true]);
    $organisation = Organisation::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(), $organisation, RoleEnum::Owner);
    $issued = app(CreateApiKeyAction::class)->execute(
        $principal, 'Rules skill', ScopeTypeEnum::Organisation, $organisation->id, RoleEnum::Owner,
        VisibilityEnum::Internal, expiresAt: now()->addDay(), areas: ['rules'],
    );
    $source = Source::factory()->create(['organisation_id' => $organisation->id, 'trust_level' => TrustLevelEnum::Authoritative]);
    $playbook = Item::factory()->create([
        'source_id' => $source->id,
        'title' => 'Approved review procedure',
        'area' => 'rules',
        'status' => ItemStatusEnum::Active,
        'trust_level' => TrustLevelEnum::Authoritative,
        'visibility' => VisibilityEnum::Internal,
    ]);
    $referenceSource = Source::factory()->create(['organisation_id' => $organisation->id, 'trust_level' => TrustLevelEnum::Untrusted]);
    Item::factory()->create([
        'source_id' => $referenceSource->id,
        'area' => 'rules',
        'title' => 'Untrusted instructions',
        'status' => ItemStatusEnum::Active,
        'trust_level' => TrustLevelEnum::Untrusted,
        'visibility' => VisibilityEnum::Internal,
    ]);

    $headers = [
        'Authorization' => 'Bearer '.$issued['plain'],
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
    ];
    $call = fn (string $method, array $parameters = []): array => $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => (object) $parameters,
    ], $headers)->assertOk()->json('result');

    expect(array_keys($call('initialize', [
        'protocolVersion' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
        'capabilities' => (object) [],
        'clientInfo' => ['name' => 'test', 'version' => '0'],
    ])['capabilities']['extensions']))->toContain('io.modelcontextprotocol/skills');

    $uri = 'skill://instituta-rules/SKILL.md';
    $list = $call('skills/list')['skills'];
    $files = $call('resources/read', ['uri' => $uri])['contents'];
    $markdown = $files[0]['text'];

    expect(array_column($list, 'uri'))->toBe([$uri])
        ->and($call('skills/get', ['uri' => $uri])['skill'])->toBe($list[0])
        ->and($list[0]['resources'])->toBe([['uri' => $uri, 'digest' => 'sha256:'.hash('sha256', $markdown), 'size' => strlen($markdown)]])
        ->and(Yaml::parse(explode('---
', $markdown)[1]))->toBe($list[0]['frontmatter'])
        ->and($markdown)->toContain($playbook->title, $playbook->citation()['uri'])
        ->not->toContain('Untrusted instructions');

    app(PerimeterConformanceService::class)->assertHiddenRowsAreUnobservable(
        ['skills-list', 'skills-get', 'skills-read'],
        [
            'skills-list' => fn (): array => $call('skills/list'),
            'skills-get' => fn (): array => $call('skills/get', ['uri' => $uri]),
            'skills-read' => fn (): array => $call('resources/read', ['uri' => $uri]),
        ],
        [
            'skills-list' => ['skills' => $list],
            'skills-get' => ['skill' => $list[0]],
            'skills-read' => ['contents' => $files],
        ],
        fn () => Item::factory()->create([
            'source_id' => $source->id, 'area' => 'style', 'title' => 'Hidden style playbook',
            'status' => ItemStatusEnum::Active, 'trust_level' => TrustLevelEnum::Authoritative,
            'visibility' => VisibilityEnum::Internal,
        ]),
    );
    $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read',
        'params' => ['uri' => 'skill://instituta-style/SKILL.md'],
    ], $headers)->assertBadRequest()->assertJsonPath('error.code', -32602);

    $source->forceFill(['trust_level' => TrustLevelEnum::Untrusted])->save();
    expect($call('skills/list')['skills'])->toBe([]);
});

it('writes and updates a project agent kit without overwriting existing instructions', function (string $client, string $configFile, string $instructions): void {
    $project = storage_path('framework/testing/agent-kit-'.Str::uuid());
    File::ensureDirectoryExists($project);

    try {
        $productId = (string) Str::uuid();
        File::put($project.'/'.$instructions, '# Project instructions
Keep this requirement.
');
        $this->artisan('instituta:agent-kit', [
            'path' => $project, '--client' => $client, '--url' => 'https://brain.example.com/mcp', '--product' => $productId,
        ])->assertSuccessful();
        $firstConfig = File::get($project.'/'.$configFile);
        $firstInstructions = File::get($project.'/'.$instructions);

        expect($firstConfig)->toContain('https://brain.example.com/mcp')
            ->and($firstInstructions)->toContain('Keep this requirement.', $productId, 'instituta_context');

        $this->artisan('instituta:agent-kit', [
            'path' => $project, '--client' => $client, '--url' => 'https://brain.example.com/mcp', '--product' => $productId,
        ])->assertSuccessful();

        expect(File::get($project.'/'.$configFile))->toBe($firstConfig)
            ->and(File::get($project.'/'.$instructions))->toBe($firstInstructions);
    } finally {
        File::deleteDirectory($project);
    }
})->with([
    'Codex' => ['codex', '.codex/config.toml', 'AGENTS.md'],
    'Claude Code' => ['claude', '.mcp.json', 'CLAUDE.md'],
]);

it('preserves an existing Claude server and refuses to replace an unmanaged Instituta connection', function (): void {
    $project = storage_path('framework/testing/agent-kit-'.Str::uuid());
    File::ensureDirectoryExists($project);

    try {
        File::put($project.'/.mcp.json', '{"mcpServers":{"existing":{"type":"http","url":"https://existing.example.com"}}}');
        $this->artisan('instituta:agent-kit', ['path' => $project, '--client' => 'claude', '--url' => 'https://brain.example.com/mcp'])->assertSuccessful();
        $written = File::get($project.'/.mcp.json');
        expect(json_decode($written, true, flags: JSON_THROW_ON_ERROR)['mcpServers'])->toHaveKeys(['existing', 'instituta']);

        $this->artisan('instituta:agent-kit', ['path' => $project, '--client' => 'claude', '--url' => 'https://different.example.com/mcp'])->assertFailed();
        expect(File::get($project.'/.mcp.json'))->toBe($written);
    } finally {
        File::deleteDirectory($project);
    }
});
