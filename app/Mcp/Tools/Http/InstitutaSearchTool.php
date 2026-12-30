<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Mcp\Support\HttpBrainContext;
use App\Services\HybridSearchService;
use App\Services\VaultSnapshotService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Exceptions\JsonRpcException;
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
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Searches indexed sections and preserves the caller's access perimeter in every mode.
 */
#[Name('instituta_search')]
#[Description('Full-text search of the brain in your perimeter. Each hit is a matching section (anchor, heading, snippet, citation), at most two per item: open it with instituta_read. No full bodies. By default it matches any of the words and, when embeddings are on, also by meaning (hybrid); the answer\'s mode says which ran.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld]
class InstitutaSearchTool extends Tool
{
    public function __construct(private readonly HttpBrainContext $brain) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->brain->snapshotSchema($schema),
            'q' => $schema->string()->description('Search text. Required if query is omitted.'),
            'query' => $schema->string()->description('Alias for q. When both are present, q takes precedence.'),
            'product_id' => $schema->string()->description('Product UUID from instituta_identity or instituta://me. Defaults to the product that opened the session.')->nullable(),
            'area' => $schema->string()->description('Optional area filter')->nullable(),
            'tag' => $schema->string()->description('Optional tag filter, written as in the file, such as area/topic')->nullable(),
            'limit' => $schema->integer()->description('Max hits (default 20, max 50)')->nullable(),
            'mode' => $schema->string()->description('hybrid (default: words and meaning when embeddings are on), keyword or semantic')->nullable(),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'product_id' => $schema->string()->nullable()->required(),
            'area' => $schema->string()->nullable()->required(),
            'mode' => $schema->string()->enum(['keyword', 'hybrid', 'semantic'])->required(),
            'message' => $schema->string(),
            'results' => $schema->array()->items($schema->object([
                'id' => $schema->string()->required(),
                'anchor' => $schema->string()->nullable()->required(),
                'heading' => $schema->string()->nullable()->required(),
                'snippet' => $schema->string()->required(),
                'trust' => $schema->string()->enum(['authoritative', 'untrusted'])->required(),
                'authority' => $schema->string()->enum(['governing', 'evidence'])->required(),
                'policy_scope' => $schema->string()->enum(['fleet', 'product', null])->nullable()->required(),
                'overridden_for_product' => $schema->boolean()->required(),
                'resolution_conflict' => $schema->boolean()->description('The selected product has conflicting claims for this policy key.'),
                'status' => $schema->string()->required(),
                'superseded_by' => $schema->string()->nullable()->required(),
                'citation' => $schema->object()->required(),
                'score' => $schema->number()->required(),
            ]))->required(),
            ...$this->brain->freezeOutputSchema($schema),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $query = $request->get('q', $request->get('query'));
        $area = $request->get('area');
        $tag = $request->get('tag');
        $mode = $request->get('mode') ?? HybridSearchService::MODE_HYBRID;
        $limit = $request->get('limit');
        $productId = $request->get('product_id');

        if ($productId !== null && ! is_string($productId)) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('product_id must be a string.'));
        }

        if (! is_string($query) || trim($query) === '' || ($area !== null && ! is_string($area)) || ($tag !== null && ! is_string($tag))) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('Send non-empty text in q (or query) and an optional string area and tag.'));
        }

        if (! in_array($mode, [HybridSearchService::MODE_HYBRID, HybridSearchService::MODE_KEYWORD, HybridSearchService::MODE_SEMANTIC], true)) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('mode must be hybrid, keyword, or semantic.'));
        }

        if ($mode === HybridSearchService::MODE_SEMANTIC && ! HybridSearchService::isSemanticAvailable()) {
            return Response::error(ContractErrorCodeEnum::EmbeddingsDisabled->mcpText('Embeddings are disabled on this install.'));
        }

        try {
            return $this->brain->readSnapshot($request, fn ($snapshot): array => $this->brain->contract()->search(
                $this->brain->perimeter(),
                $this->brain->apiKey(),
                $query,
                $area,
                is_numeric($limit) ? (int) $limit : 20,
                $mode,
                $productId ?? VaultSnapshotService::contextDefaults()?->productId,
                $snapshot,
                embeddingTimeoutSeconds: HttpBrainContext::EMBEDDING_TIMEOUT_SECONDS,
                shouldValidateProduct: true,
                tag: $tag,
            ), shouldLoadContextDefaults: true);
        } catch (ContractException|JsonRpcException|McpDatabaseTimeoutException|PDOException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);

            return Response::error(ContractErrorCodeEnum::SearchUnsupported->mcpText($exception->getMessage()));
        } catch (Throwable $exception) {
            report($exception);

            return Response::error(ContractErrorCodeEnum::RequestFailed->mcpText('search failed'));
        }
    }
}
