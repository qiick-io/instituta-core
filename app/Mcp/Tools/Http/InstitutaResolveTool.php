<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Mcp\Support\HttpBrainContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('instituta_resolve')]
#[Description('Resolved entries for one product. Authoritative entries take precedence, then specificity (product, company, organisation). Treat untrusted entries as reference material.')]
#[IsReadOnly]
class InstitutaResolveTool extends Tool
{
    public function __construct(private readonly HttpBrainContext $brain) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->brain->snapshotSchema($schema),
            'product_id' => $schema->string()->description('Product UUID')->required(),
            'area' => $schema->string()->description('Optional area filter')->nullable(),
            'include_inactive' => $schema->boolean()->description('Also let draft, deprecated and superseded entries win (default false: they show only when no active entry exists)')->nullable(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->brain->readSnapshot($request, fn ($snapshot): array => $this->brain->contract()->resolve(
            $this->brain->perimeter(),
            $this->brain->apiKey(),
            (string) $request->get('product_id'),
            $request->get('area'),
            (bool) $request->get('include_inactive', false),
            $snapshot,
        ) ?? throw new ContractException(ContractErrorCodeEnum::NotFound, 'Product not found.'));
    }
}
