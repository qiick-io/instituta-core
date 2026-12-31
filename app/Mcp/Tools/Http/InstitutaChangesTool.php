<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Enums\ContractErrorCodeEnum;
use App\Enums\ItemChangeKindEnum;
use App\Exceptions\ContractException;
use App\Mcp\Support\HttpBrainContext;
use App\Services\VaultSnapshotService;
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
 * The change feed (#228) for agents that keep a memory of the brain.
 */
#[Name('instituta_changes')]
#[Description('Refresh cached brain items from a paginated feed of creations, edits, moves and removals, oldest first. Follow next_cursor until null, even on an empty page.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class InstitutaChangesTool extends Tool
{
    public function __construct(private readonly HttpBrainContext $brain) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'since' => $schema->string()->description('ISO 8601 date-time, or a vault version label such as instituta@v12')->required(),
            'area' => $schema->string()->description('Optional area filter')->nullable(),
            'product_id' => $schema->string()->format('uuid')->description('Product UUID from instituta://me. Includes the selected product and inherited content.')->nullable(),
            'session' => $schema->string()->description('Context session: defaults product_id when omitted. Does not change the since watermark.')->nullable(),
            'type' => $schema->string()->max(32)->description('Optional item type filter, such as rule or decision.')->nullable(),
            'kind' => $schema->string()->enum(ItemChangeKindEnum::class)->description('Optional change kind filter.')->nullable(),
            'cursor' => $schema->string()->description('next_cursor from the previous page')->nullable(),
            'limit' => $schema->integer()->description('Max changes (default 50, max 200)')->nullable(),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'since' => $schema->string()->required(),
            'snapshot' => $schema->string()->nullable()->description('Upper vault label of this page.')->required(),
            'changes' => $schema->array()->items($schema->object([
                'kind' => $schema->string()->enum(['created', 'updated', 'moved', 'removed'])->required(),
                'type' => $schema->string()->nullable()->required(),
                'item' => $schema->string()->required(),
                'stable_key' => $schema->string()->required(),
                'changed_sections' => $schema->array()->items($schema->string())->nullable()->required(),
                'changed_at' => $schema->string()->required(),
                'trust' => $schema->string()->enum(['authoritative', 'untrusted'])->required(),
                'citation' => $schema->object()->required(),
            ]))->required(),
            'next_cursor' => $schema->string()->nullable()->required(),
            ...$this->brain->freezeOutputSchema($schema),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $since = $request->get('since');

        if (! is_string($since) || trim($since) === '') {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('since is required.'));
        }

        $area = $request->get('area');
        $productSelector = $request->get('product_id');
        if ($productSelector !== null && ! is_string($productSelector)) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('product_id must be a UUID.'));
        }

        $session = $request->get('session');
        if ($session !== null && ! is_string($session)) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('session must be a string.'));
        }

        $type = $request->get('type');
        if ($type !== null && ! is_string($type)) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('type must be a string.'));
        }

        $kind = $request->get('kind');
        if ($kind !== null && ! is_string($kind)) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('kind must be a string.'));
        }
        if (is_string($kind) && $kind !== '' && ItemChangeKindEnum::tryFrom($kind) === null) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('kind must be created, updated, moved or removed.'));
        }
        if (is_string($type) && strlen($type) > 32) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('type is too long.'));
        }

        $cursor = $request->get('cursor');
        if (is_string($cursor) && trim($cursor) === '') {
            $cursor = null;
        }
        if ($cursor !== null && ! is_string($cursor)) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('cursor must be a string.'));
        }

        $limit = $request->get('limit');

        try {
            $perimeter = $this->brain->perimeter();
            if (is_string($session) && $session !== '') {
                app(VaultSnapshotService::class)->select($perimeter, $this->brain->apiKey(), $session, null, shouldLoadContextDefaults: true);
            }

            $productId = $this->brain->contract()->productIdForSelector($perimeter, $this->brain->sessionProductSelector($request) ?? $productSelector);

            return Response::structured($this->brain->contract()->changes(
                $perimeter,
                $this->brain->apiKey(),
                $since,
                is_string($area) && $area !== '' ? $area : null,
                is_string($cursor) ? $cursor : null,
                is_numeric($limit) ? (int) $limit : 50,
                $productId,
                is_string($type) && $type !== '' ? $type : null,
                is_string($kind) && $kind !== '' ? $kind : null,
            ));
        } catch (ContractException $exception) {
            return Response::error($exception->errorCode->mcpText($exception->getMessage()));
        }
    }
}
