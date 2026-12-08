<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Data\McpSourceActorData;
use App\Enums\ApiKeyScopeEnum;
use App\Mcp\Concerns\ManagesSourcesTrait;
use App\Services\Mcp\McpSourceManagementService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Lists the sources the brain reads and the connections new sources can use, never their secrets.
 */
#[Name('instituta_sources')]
#[Description('List the repositories the brain reads (sources) with sync status, last sync report, trust and pending requests, and the organisation\'s usable connections (name, host, kind, read-only flag, expiry; never tokens or hints). Pass source_id to read one source\'s sync status and errors. Needs sources:read; connections are listed only when the key and the person who created it are owners. It changes nothing. Adding a connection or any secret is never done over MCP: give a person links.connections or links.add_source to open in Instituta.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class InstitutaSourcesTool extends Tool
{
    use ManagesSourcesTrait;

    public function __construct(private readonly McpSourceManagementService $sources) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'source_id' => $schema->string()->description('Optional source UUID: return only this source')->nullable(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runSourceTool($request, fn (McpSourceActorData $actor, array $arguments): array => [
            'sources' => $this->sources->sources($actor, $arguments['source_id'] ?? null),
            'connections' => $this->sources->connections($actor),
            'links' => $this->sources->links(),
        ]);
    }

    protected function requiredScope(): ApiKeyScopeEnum
    {
        return ApiKeyScopeEnum::SourcesRead;
    }

    protected function argumentRules(): array
    {
        return ['source_id' => ['nullable', 'uuid']];
    }
}
