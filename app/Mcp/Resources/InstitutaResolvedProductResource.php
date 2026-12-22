<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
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
 * The product view and REST resolution share the same access and precedence rules.
 */
#[Name('resolved-product')]
#[MimeType('application/json')]
#[Description('The resolved brain view for one product: the most specific entry per key (product over company over organisation).')]
class InstitutaResolvedProductResource extends Resource implements HasUriTemplate
{
    public function __construct(private readonly HttpBrainContext $brain = new HttpBrainContext) {}

    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('instituta://products/{product_id}/resolved');
    }

    public function handle(Request $request): Response
    {
        try {
            $productId = $this->brain->contract()->productIdForSelector($this->brain->perimeter(), (string) $request->get('product_id'));
        } catch (ContractException) {
            return Response::error(ContractErrorCodeEnum::NotFound->mcpText('Product not found. Use a UUID or unique slug from instituta://me.'));
        }

        if ($productId === null) {
            return Response::error(ContractErrorCodeEnum::NotFound->mcpText('Product not found.'));
        }

        $resolved = $this->brain->contract()->resolve(
            $this->brain->perimeter(),
            $this->brain->apiKey(),
            $productId,
            null,
        );

        return $resolved === null
            ? Response::error(ContractErrorCodeEnum::NotFound->mcpText('Product not found.'))
            : $this->brain->resourceJson($resolved);
    }
}
