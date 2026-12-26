<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Enums\ContractErrorCodeEnum;
use App\Mcp\Concerns\ReadsRequestedSectionsTrait;
use App\Mcp\Support\HttpBrainContext;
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
#[Description('Read by exact item UUID, canonical URI, stable key, or path. Pass id for a whole item, id and anchor for one section, or sections for a batch of up to 20. Use session or as_of to pin reads. Parent sections list child anchors. A wrong anchor lists available anchors when the note can be read.')]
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
            'format' => $schema->string()->enum(['markdown'])->description('For a whole item, return Markdown as the only section text format.'),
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
            'body' => $schema->string()->required(),
            'markdown' => $schema->string()->nullable()->required(),
            'section_hash' => $schema->string()->nullable()->required(),
            'content_hash' => $schema->string()->nullable()->required(),
            'citation' => $schema->object()->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $reference = $request->get('id');
        $anchor = $request->get('anchor');
        $format = $request->get('format');
        if ($format !== null && ($format !== 'markdown' || $anchor !== null || array_key_exists('sections', $request->all()))) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('Use format: markdown with a whole-item id.'));
        }

        if (array_key_exists('sections', $request->all())) {
            $requestedSections = $this->requestedSections($request);

            if ($requestedSections === null || $reference !== null || $anchor !== null) {
                return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText(self::INVALID_SECTIONS_MESSAGE.' Omit id and anchor for a batch.'));
            }

            return $this->brain->readSnapshot($request, fn ($snapshot): array => $this->brain->contract()->getSections(
                $this->brain->perimeter(),
                $this->brain->apiKey(),
                $requestedSections,
                $snapshot,
                shouldIncludeAnchors: true,
            ));
        }

        if (! is_string($reference) || trim($reference) === '' || ($anchor !== null && (! is_string($anchor) || trim($anchor) === ''))) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('Send an item id and optional anchor, or a sections batch.'));
        }

        return $this->brain->readSnapshot($request, fn ($snapshot): array => $anchor === null
            ? ['item' => $this->brain->contract()->get($this->brain->perimeter(), $this->brain->apiKey(), $reference, $snapshot, isMarkdownOnly: $format === 'markdown')]
            : $this->brain->contract()->getSectionResponse($this->brain->perimeter(), $this->brain->apiKey(), $reference, $anchor, $snapshot));
    }
}
