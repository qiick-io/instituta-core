<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Mcp\Support\HttpBrainContext;
use App\Services\HybridSearchService;
use App\Services\IndexedContractService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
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
#[Description('Full-text search of the brain in your perimeter. Each result is one item with its metadata once and its matching sections in hits (anchor, heading, snippet), at most two per item: open one with instituta_read, id and anchor. No full bodies. By default it matches any of the words and, when embeddings are on, also by meaning (hybrid); the answer\'s mode says which ran, and limit the hit cap applied. With embeddings off, semantic mode runs keyword search instead and says so in message.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld]
class InstitutaSearchTool extends Tool
{
    private const int DEFAULT_LIMIT = 20;

    /** Item metadata sent once per result. The other hit fields describe one section. */
    private const array ITEM_FIELDS = [
        'id', 'stable_key', 'title', 'summary', 'type', 'area', 'product_id', 'policy_scope',
        'overridden_for_product', 'resolution_conflict', 'trust', 'citation',
    ];

    public function __construct(private readonly HttpBrainContext $brain) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->brain->snapshotSchema($schema),
            'q' => $schema->string()->description('Search text. Required if query is omitted.'),
            'query' => $schema->string()->description('Alias for q. When both are present, q takes precedence.'),
            'product_id' => $schema->string()->description('Product UUID from instituta_identity or instituta://me. Defaults to the product that opened the session.')->nullable(),
            'all_products' => $schema->boolean()->description(HttpBrainContext::ALL_PRODUCTS_DESCRIPTION),
            'area' => $schema->string()->description('Optional area filter')->nullable(),
            'tag' => $schema->string()->description('Optional tag filter, written as in the file, such as area/topic')->nullable(),
            'limit' => $schema->integer()->description('Max section hits (default 20, max 50). The answer reports the limit applied.')->nullable(),
            'mode' => $schema->string()->description('hybrid (default: words and meaning when embeddings are on), keyword, or semantic (falls back to keyword with a note when embeddings are off)')->nullable(),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'product_id' => $schema->string()->nullable()->required(),
            'area' => $schema->string()->nullable()->required(),
            'mode' => $schema->string()->enum(['keyword', 'hybrid', 'semantic'])->required(),
            'message' => $schema->string(),
            'limit' => $schema->integer()->required(),
            'requested_limit' => $schema->integer(),
            'results' => $schema->array()->items($schema->object([
                'id' => $schema->string()->required(),
                'stable_key' => $schema->string()->required(),
                'title' => $schema->string()->required(),
                'summary' => $schema->string()->required(),
                'type' => $schema->string()->nullable()->required(),
                'area' => $schema->string()->nullable()->required(),
                'product_id' => $schema->string()->nullable()->required(),
                'trust' => $schema->string()->enum(['authoritative', 'untrusted'])->required(),
                'policy_scope' => $schema->string()->enum(['fleet', 'product', null])->nullable()->required(),
                'overridden_for_product' => $schema->boolean()->required(),
                'resolution_conflict' => $schema->boolean()->description('The selected product has conflicting claims for this policy key.'),
                'citation' => $schema->object()->required(),
                'hits' => $schema->array()->items($schema->object([
                    'anchor' => $schema->string()->nullable()->required(),
                    'heading' => $schema->string()->nullable()->required(),
                    'snippet' => $schema->string()->required(),
                    'authority' => $schema->string()->enum(['governing', 'evidence'])->required(),
                    'status' => $schema->string()->required(),
                    'superseded_by' => $schema->string()->nullable()->required(),
                    'token_estimate' => $schema->integer()->required(),
                    'score' => $schema->number()->required(),
                    'match' => $schema->string()->enum(['keyword', 'semantic', 'both']),
                ]))->required(),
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

        if (! is_string($query) || trim($query) === '' || ($area !== null && ! is_string($area)) || ($tag !== null && ! is_string($tag))) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('Send non-empty text in q (or query) and an optional string area and tag.'));
        }

        if (! in_array($mode, [HybridSearchService::MODE_HYBRID, HybridSearchService::MODE_KEYWORD, HybridSearchService::MODE_SEMANTIC], true)) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('mode must be hybrid, keyword, or semantic.'));
        }

        $requestedLimit = is_numeric($limit) ? (int) $limit : self::DEFAULT_LIMIT;
        $appliedLimit = max(1, min(IndexedContractService::MAX_SEARCH_HITS, $requestedLimit));

        try {
            return $this->brain->readSnapshot($request, fn ($snapshot): array => $this->groupedByItem($this->brain->contract()->search(
                $this->brain->perimeter(),
                $this->brain->apiKey(),
                $query,
                $area,
                $appliedLimit,
                $mode,
                $this->brain->sessionProductSelector($request),
                $snapshot,
                embeddingTimeoutSeconds: HttpBrainContext::EMBEDDING_TIMEOUT_SECONDS,
                shouldValidateProduct: true,
                tag: $tag,
            ), $appliedLimit, $requestedLimit), shouldLoadContextDefaults: true);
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

    /**
     * Send item metadata once per item instead of on every section hit.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    private function groupedByItem(array $answer, int $appliedLimit, int $requestedLimit): array
    {
        $items = [];
        foreach ($answer['results'] as $hit) {
            $id = (string) $hit['id'];
            $items[$id] ??= [...Arr::only($hit, self::ITEM_FIELDS), 'hits' => []];
            $items[$id]['hits'][] = Arr::except($hit, self::ITEM_FIELDS);
        }

        foreach ($items as &$item) {
            unset($item['citation']['section']);
        }
        unset($item);

        $answer['results'] = array_values($items);
        $answer['limit'] = $appliedLimit;
        if ($requestedLimit !== $appliedLimit) {
            $answer['requested_limit'] = $requestedLimit;
        }

        return $answer;
    }
}
