<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Actions\QueueSourceSyncAction;
use App\Data\McpSourceActorData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Mcp\Concerns\ManagesSourcesTrait;
use App\Mcp\Support\HttpBrainContext;
use App\Models\Source;
use App\Services\Mcp\McpSourceManagementService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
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
#[Description('Queue a sync of one source, like "Sync now" on the Sources page. Needs sources:write, and the key and the person who created it must be owners who may manage the source. The key and the person who created it need access to the whole scope (no area or folder limits). Returns sync requested when this call queued a sync, or coalesced when a queued or running sync already covers it. It never changes settings or trust. Poll instituta_sources with source_id for sync_status and last_sync.')]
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

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'sync' => $schema->string()->enum(['requested', 'coalesced'])->required(),
            'source_id' => $schema->string()->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runSourceTool($request, function (McpSourceActorData $actor, array $arguments): array {
            $source = DB::transaction(fn (): Source => $this->sources->manageableSource($actor, $arguments['source_id']));
            $this->auditedSourceId = $source->id;

            if (Queue::connection()::class === SyncQueue::class) {
                throw new ContractException(ContractErrorCodeEnum::RequestFailed, 'MCP source sync requires a background queue.');
            }

            // The queue's own uniqueness lock decides, like "Sync now" in the web UI; a stale status flag does not.
            $this->auditDetails['sync'] = 'failed';
            $hasDispatched = $this->sources->asPerson($actor, fn (): bool => app(QueueSourceSyncAction::class)->dispatchNow(
                $source,
                beforeDispatch: fn () => $this->auditCall(app(HttpBrainContext::class), $actor, 'ok', ['sync' => 'requested']),
            ));
            $this->auditDetails['sync'] = $hasDispatched ? 'requested' : 'coalesced';

            return ['sync' => $this->auditDetails['sync'], 'source_id' => $source->id];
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
