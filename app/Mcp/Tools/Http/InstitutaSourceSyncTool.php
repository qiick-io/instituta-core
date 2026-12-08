<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Actions\QueueSourceSyncAction;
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
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * "Sync now" over MCP: queues a sync like the Sources page does.
 */
#[Name('instituta_source_sync')]
#[Description('Queue a sync of one source, like "Sync now" on the Sources page. Needs sources:write, and the key and the person who created it must be owners who may manage the source. It never changes settings or trust. Poll instituta_sources with source_id for sync_status and last_sync_report.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class InstitutaSourceSyncTool extends Tool
{
    use ManagesSourcesTrait;

    public function __construct(private readonly McpSourceManagementService $sources) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'source_id' => $schema->string()->description('Source UUID from instituta_sources')->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runSourceTool($request, function (McpSourceActorData $actor, array $arguments): array {
            $source = $this->sources->manageableSource($actor, $arguments['source_id']);
            $this->sources->asPerson($actor, static fn () => app(QueueSourceSyncAction::class)->execute($source));
            $this->sources->log($actor, 'source.sync_requested', $source);

            return ['source' => $this->sources->sources($actor, $source->id)[0] ?? null];
        });
    }

    protected function requiredScope(): ApiKeyScopeEnum
    {
        return ApiKeyScopeEnum::SourcesWrite;
    }

    protected function argumentRules(): array
    {
        return ['source_id' => ['required', 'uuid']];
    }
}
