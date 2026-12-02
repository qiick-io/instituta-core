<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Enums\ContractErrorCodeEnum;
use App\Mcp\Support\HttpBrainContext;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Support\UriTemplate;

/**
 * Visible neighbours and links of an item. Use depth 1 or 2.
 */
#[Name('item-graph')]
#[MimeType('application/json')]
#[Description('Visible neighbours and links of an item. Use depth 1 or 2.')]
class InstitutaItemGraphResource extends Resource implements HasUriTemplate
{
    public function __construct(private readonly HttpBrainContext $brain) {}

    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('instituta://items/{reference}/graph/{depth}');
    }

    public function handle(Request $request): Response
    {
        $depth = $request->get('depth');

        if (! in_array($depth, ['1', '2'], true)) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('depth must be 1 or 2.'));
        }

        return $this->brain->resourceJson($this->brain->contract()->graph(
            $this->brain->perimeter(),
            $this->brain->apiKey(),
            rawurldecode((string) $request->get('reference')),
            (int) $depth,
        ));
    }
}
