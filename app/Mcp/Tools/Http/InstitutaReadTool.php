<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Mcp\Concerns\ReadsRequestedSectionsTrait;
use App\Mcp\Support\HttpBrainContext;
use App\Models\Product;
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
 * Exact item and section reads share the same snapshot and access checks.
 */
#[Name('instituta_read')]
#[Description('Read by exact item UUID, canonical URI, stable key, or path. For a long item, start with id and view: outline, or read the outline resource at instituta://items/{reference}/outline. Pass id and anchor for one section, or sections for a batch of up to 20. Section text is markdown; format: full adds the plain body and blocks. Use session or as_of to pin reads.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class InstitutaReadTool extends Tool
{
    use ReadsRequestedSectionsTrait;

    public function __construct(private readonly HttpBrainContext $brain) {}

    public function schema(JsonSchema $schema): array
    {
        $sectionList = $this->requestedSectionsSchema($schema);

        return [
            ...$this->brain->snapshotSchema($schema),
            'id' => $schema->string()->description('Exact item UUID, canonical URI, stable key, or path'),
            'anchor' => $schema->string()->description('Section anchor when reading a single item'),
            'sections' => $sectionList['sections']->required(false),
            'format' => $schema->string()->enum(['markdown', 'full'])->description('markdown (default) sends each section once as Markdown. full adds the plain-text body and typed blocks.'),
            'view' => $schema->string()->enum(['outline'])->description('With id, list headings, anchors and reading cost without section text.'),
            'product_id' => $schema->string()->format('uuid')->description('Product for policy authority in an exact read. Defaults to the session product or the credential’s product.')->nullable(),
            'all_products' => $schema->boolean()->description(HttpBrainContext::ALL_PRODUCTS_DESCRIPTION),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'item' => $schema->object([
                'id' => $schema->string()->required(),
                'stable_key' => $schema->string()->required(),
                'trust' => $schema->string()->enum(['authoritative', 'untrusted'])->required(),
                'origin' => $schema->object()->required(),
                'sections' => $schema->array()->items($schema->object())->required(),
                'tables' => $schema->array()->items($schema->object())->required(),
                'response_token_estimate' => $schema->integer(),
            ])->nullable(),
            'section' => $schema->object($this->sectionOutputSchema($schema))->nullable(),
            'available_anchors' => $schema->array()->items($schema->string()),
            'product_id' => $schema->string(),
            'outline' => $schema->object([
                'id' => $schema->string()->required(),
                'stable_key' => $schema->string()->required(),
                'trust' => $schema->string()->enum(['authoritative', 'untrusted'])->required(),
                'path' => $schema->string()->required(),
                'token_estimate' => $schema->integer()->required(),
                'sections' => $schema->array()->items($schema->object([
                    'anchor' => $schema->string()->required(),
                    'heading' => $schema->string()->required(),
                    'level' => $schema->integer()->required(),
                    'token_estimate' => $schema->integer()->required(),
                    'block_types' => $schema->array()->items($schema->string())->required(),
                ]))->required(),
                'citation' => $schema->object()->required(),
                ...$this->brain->freezeOutputSchema($schema),
            ])->nullable(),
            'sections' => $schema->array()->items($schema->object([
                'item' => $schema->string()->required(),
                'anchor' => $schema->string()->required(),
                'section' => $schema->object($this->sectionOutputSchema($schema)),
                'error' => $schema->string()->enum(['not_found']),
                'available_anchors' => $schema->array()->items($schema->string()),
            ])),
        ];
    }

    /** @return array<string, mixed> */
    private function sectionOutputSchema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->required(),
            'anchor' => $schema->string()->required(),
            'child_anchors' => $schema->array()->items($schema->string()),
            'trust' => $schema->string()->enum(['authoritative', 'untrusted'])->required(),
            'authority' => $schema->string()->enum(['governing', 'evidence'])->required(),
            'status' => $schema->string()->required(),
            'superseded_by' => $schema->string()->nullable()->required(),
            'body' => $schema->string()->description('Plain-text copy, only with format: full.'),
            'markdown' => $schema->string()->nullable()->required(),
            'section_hash' => $schema->string()->nullable()->required(),
            'content_hash' => $schema->string()->nullable()->required(),
            'policy_scope' => $schema->string()->enum(['fleet', 'product', null])->nullable(),
            'overridden_for_product' => $schema->boolean(),
            'resolution_conflict' => $schema->boolean(),
            'citation' => $schema->object()->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $reference = $request->get('id');
        $anchor = $request->get('anchor');
        $format = $request->get('format');
        $view = $request->get('view');
        $hasBatch = array_key_exists('sections', $request->all());
        if ($format !== null && $format !== 'markdown' && $format !== 'full') {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('format must be markdown or full.'));
        }

        if ($view !== null) {
            if ($view !== 'outline' || ! is_string($reference) || trim($reference) === '' || $anchor !== null || $hasBatch || $format !== null) {
                return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('Use view: outline with an item id and optional session, as_of, or product_id.'));
            }

            return $this->brain->readSnapshot($request, function ($snapshot) use ($reference, $request): array {
                $contract = $this->brain->contract();
                $perimeter = $this->brain->perimeter();
                $productId = $this->brain->sessionProductSelector($request)
                    ?? ($perimeter->scopeType === ScopeTypeEnum::Product ? $perimeter->scopeId : null);
                $selectedProduct = $contract->productForSelector($perimeter, $productId);
                $payload = [
                    'outline' => $contract->outline($perimeter, $this->brain->apiKey(), $reference, $snapshot, $selectedProduct)
                        ?? throw self::notFound(),
                ];
                if ($selectedProduct !== null) {
                    $payload['product_id'] = $selectedProduct->id;
                }

                return $payload;
            }, shouldLoadContextDefaults: true);
        }

        $contract = $this->brain->contract();
        $perimeter = $this->brain->perimeter();
        $key = $this->brain->apiKey();
        // Markdown alone carries the text; body and blocks repeat it and are opt-in.
        $isMarkdownOnly = $format !== 'full';

        if ($hasBatch) {
            $requestedSections = $this->requestedSections($request);
            if ($requestedSections === null || $reference !== null || $anchor !== null) {
                return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText(self::INVALID_SECTIONS_MESSAGE.' Omit id and anchor for a batch.'));
            }

            $read = function ($snapshot, ?Product $selectedProduct) use ($contract, $perimeter, $key, $requestedSections, $isMarkdownOnly): array {
                $payload = $contract->getSections($perimeter, $key, $requestedSections, $snapshot, shouldIncludeAnchors: true, policyProduct: $selectedProduct);
                if ($isMarkdownOnly) {
                    $payload['sections'] = array_map($this->markdownSection(...), $payload['sections']);
                }

                return $payload;
            };
        } elseif (! is_string($reference) || trim($reference) === '' || ($anchor !== null && (! is_string($anchor) || trim($anchor) === ''))) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('Send an item id and optional anchor, or a sections batch.'));
        } elseif ($anchor !== null) {
            $read = function ($snapshot, ?Product $selectedProduct) use ($contract, $perimeter, $key, $reference, $anchor, $isMarkdownOnly): array {
                $payload = $contract->getSectionResponse($perimeter, $key, $reference, $anchor, $snapshot, policyProduct: $selectedProduct);

                return $isMarkdownOnly ? $this->markdownSection($payload) : $payload;
            };
        } else {
            $read = function ($snapshot, ?Product $selectedProduct) use ($contract, $perimeter, $key, $reference, $isMarkdownOnly): array {
                // A recalled lesson is one section: its citation path or ID opens it without the anchor, in the same single read.
                $item = $contract->get($perimeter, $key, $reference, $snapshot, isMarkdownOnly: $isMarkdownOnly, policyProduct: $selectedProduct, shouldOpenLessons: true);
                if ($item !== null && array_key_exists('section', $item) && ! array_key_exists('sections', $item)) {
                    return $isMarkdownOnly ? $this->markdownSection($item) : $item;
                }

                return ['item' => $item];
            };
        }

        return $this->brain->readSnapshot($request, function ($snapshot) use ($contract, $perimeter, $read, $request): array {
            $productId = $this->brain->sessionProductSelector($request)
                ?? ($perimeter->scopeType === ScopeTypeEnum::Product ? $perimeter->scopeId : null);
            $selectedProduct = $contract->productForSelector($perimeter, $productId);
            $payload = $read($snapshot, $selectedProduct);
            // A hidden item answers like a missing one, so the error never tells which it is.
            if ((array_key_exists('item', $payload) && $payload['item'] === null)
                || (array_key_exists('section', $payload) && $payload['section'] === null && ! isset($payload['available_anchors']))) {
                throw self::notFound();
            }

            if ($selectedProduct !== null && (isset($payload['item']) || isset($payload['section']) || isset($payload['sections']))) {
                $payload['product_id'] = $selectedProduct->id;
            }

            return $payload;
        }, shouldLoadContextDefaults: true);
    }

    private static function notFound(): ContractException
    {
        return new ContractException(ContractErrorCodeEnum::NotFound, 'No readable item has this id. Send its UUID, path, stable key or canonical URI from a citation, or find it with instituta_search.');
    }

    /**
     * Keep hashes and recovery hints when removing duplicate text, including for lesson reads.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    private function markdownSection(array $answer): array
    {
        if (isset($answer['section'])) {
            $answer['section']['markdown'] ??= $answer['section']['body'];
            unset($answer['section']['body'], $answer['section']['blocks']);
        }

        return $answer;
    }
}
