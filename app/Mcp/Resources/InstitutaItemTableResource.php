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
 * One structured table and its rows inside a visible item.
 */
#[Name('item-table')]
#[MimeType('application/json')]
#[Description('One structured table and its rows inside a visible item.')]
class InstitutaItemTableResource extends Resource implements HasUriTemplate
{
    public function __construct(private readonly HttpBrainContext $brain) {}

    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('instituta://items/{reference}/tables/{table_key}');
    }

    public function handle(Request $request): Response
    {
        $table = $this->brain->contract()->table(
            $this->brain->perimeter(),
            $this->brain->apiKey(),
            rawurldecode((string) $request->get('reference')),
            rawurldecode((string) $request->get('table_key')),
        );

        return $table === null
            ? Response::error(ContractErrorCodeEnum::NotFound->mcpText('Table not found.'))
            : $this->brain->resourceJson($table);
    }
}
