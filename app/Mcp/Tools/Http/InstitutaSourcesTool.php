<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Data\McpSourceActorData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\GitCredentialKindEnum;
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
#[Description('List the repositories the brain reads (sources) as a status view: ids, provider, host, schedule, sync_status, last_sync (reason code and counts), trust and pending requests, and the organisation\'s usable connections (id, host, kind, read-only flag, expiry; never names, tokens or hints). Pass source_id to read one source\'s sync status. For lists, pass next_cursor as cursor and next_connection_cursor as connection_cursor to continue each list. Needs sources:read; connections are listed only when the key and the person who created it are owners. It changes nothing. Adding a source, editing its name, branch, folder or repository, adding a connection and reading sync details are done by a person in Instituta: give them links.add_source, links.connections or a source\'s manage_url.')]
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
            'cursor' => $schema->string()->description('The previous page’s next_cursor.')->nullable(),
            'connection_cursor' => $schema->string()->description('The previous page’s next_connection_cursor.')->nullable(),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'sources' => $schema->array()->items($this->sourceStatusOutputSchema($schema))->required(),
            'connections' => $schema->array()->items($schema->object([
                'id' => $schema->string()->required(),
                'host' => $schema->string()->required(),
                'kind' => $schema->string()->enum(GitCredentialKindEnum::class)->required(),
                'is_read_only' => $schema->boolean()->required(),
                'expires_at' => $schema->string()->required(),
            ])->withoutAdditionalProperties())->required(),
            'next_cursor' => $schema->string()->nullable()->required(),
            'next_connection_cursor' => $schema->string()->nullable()->required(),
            'links' => $schema->object([
                'add_source' => $schema->string()->required(),
                'connections' => $schema->string()->required(),
                'source' => $schema->union(['null'])->required(),
            ])->withoutAdditionalProperties()->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runSourceTool($request, function (McpSourceActorData $actor, array $arguments): array {
            $sources = $this->sources->sources($actor, $arguments['source_id'] ?? null, $arguments['cursor'] ?? null);
            $connections = $this->sources->connections($actor, $arguments['connection_cursor'] ?? null);
            $limit = McpSourceManagementService::LIST_LIMIT;
            // Only a targeted read of a source found inside the perimeter names it in the audit.
            $this->auditedSourceId = isset($arguments['source_id']) && $sources !== [] ? $sources[0]['id'] : null;

            return [
                'sources' => array_slice($sources, 0, $limit),
                'connections' => array_slice($connections, 0, $limit),
                'next_cursor' => isset($sources[$limit]) ? $sources[$limit - 1]['id'] : null,
                'next_connection_cursor' => isset($connections[$limit]) ? $connections[$limit - 1]['id'] : null,
                'links' => $this->sources->links(),
            ];
        });
    }

    protected function requiredScope(): ApiKeyScopeEnum
    {
        return ApiKeyScopeEnum::SourcesRead;
    }

    protected function argumentRules(): array
    {
        return [
            'source_id' => ['nullable', 'uuid'],
            'cursor' => ['nullable', 'uuid', 'prohibits:source_id'],
            'connection_cursor' => ['nullable', 'uuid'],
        ];
    }
}
