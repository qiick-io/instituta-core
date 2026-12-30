<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Mcp\Support\HttpBrainContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** Provides tool-only clients with the same connection details as the identity resource. */
#[Name('instituta_identity')]
#[Description('Show this connection’s identity, readable products and sources, and access limits. Returns the same view as instituta://me. Use a visible product UUID when starting a task with instituta_context.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class InstitutaIdentityTool extends Tool
{
    public function __construct(private readonly HttpBrainContext $brain) {}

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'principal' => $schema->object()->required(),
            'perimeter' => $schema->object()->required(),
            'scopes' => $schema->array()->items($schema->object())->required(),
            'sources' => $schema->array()->items($schema->object([
                'id' => $schema->string()->required(),
                'name' => $schema->string()->required(),
                'scope_type' => $schema->string()->required(),
                'scope_name' => $schema->string()->required(),
            ]))->required(),
            'products' => $schema->array()->items($schema->object([
                'id' => $schema->string()->required(),
                'name' => $schema->string()->required(),
                'slug' => $schema->string()->required(),
            ]))->required(),
            'limits' => $schema->array()->items($schema->object([
                'topic' => $schema->string()->required(),
                'message' => $schema->string()->required(),
            ]))->required(),
            ...$this->brain->freezeOutputSchema($schema),
        ];
    }

    public function handle(): ResponseFactory
    {
        return Response::structured($this->brain->identity($this->name()));
    }
}
