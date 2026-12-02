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
 * Section anchors, headings and reading cost for an item.
 */
#[Name('item-outline')]
#[MimeType('application/json')]
#[Description('Section anchors, headings and reading cost for an item.')]
class InstitutaItemOutlineResource extends Resource implements HasUriTemplate
{
    public function __construct(private readonly HttpBrainContext $brain) {}

    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('instituta://items/{reference}/outline');
    }

    public function handle(Request $request): Response
    {
        $outline = $this->brain->contract()->outline(
            $this->brain->perimeter(),
            $this->brain->apiKey(),
            rawurldecode((string) $request->get('reference')),
        );

        return $outline === null
            ? Response::error(ContractErrorCodeEnum::NotFound->mcpText('Item not found.'))
            : $this->brain->resourceJson($outline);
    }
}
