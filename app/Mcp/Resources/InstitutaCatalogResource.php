<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Enums\ContractErrorCodeEnum;
use App\Mcp\Support\HttpBrainContext;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Support\UriTemplate;

/**
 * Browse visible item summaries without bodies. Use first for the first page, then next_cursor.
 */
#[Name('item-catalog')]
#[MimeType('application/json')]
#[Description('Browse visible item summaries without bodies. Use first for the first page, then next_cursor.')]
class InstitutaCatalogResource extends Resource implements HasUriTemplate
{
    public function __construct(private readonly HttpBrainContext $brain) {}

    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('instituta://items/page/{cursor}');
    }

    public function handle(Request $request): Response
    {
        $cursor = $request->get('cursor');

        if ($cursor !== 'first' && (! is_string($cursor) || ! Str::isUuid($cursor))) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('cursor must be first or a valid UUID.'));
        }

        return $this->brain->resourceJson($this->brain->contract()->list(
            $this->brain->perimeter(),
            $this->brain->apiKey(),
            cursor: $cursor === 'first' ? null : $cursor,
        ));
    }
}
