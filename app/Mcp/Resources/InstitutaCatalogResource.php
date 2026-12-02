<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Brain\Enums\ItemStatusEnum;
use App\Mcp\Support\HttpBrainContext;
use App\Mcp\Support\McpPageUriTemplate;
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
        return new McpPageUriTemplate('instituta://catalog/page', ['area', 'type', 'status', 'limit']);
    }

    public function handle(Request $request): Response
    {
        $textFilter = ['string', 'regex:/\A[^\x00]*\z/u'];

        return $this->brain->readPage($request, [
            'area' => $textFilter,
            'type' => $textFilter,
            'status' => ['string', 'in:'.implode(',', array_column(ItemStatusEnum::cases(), 'value'))],
        ], fn (?string $cursor, int $limit, array $filters): array => $this->brain->contract()->list(
            $this->brain->perimeter(),
            $this->brain->apiKey(),
            area: $filters['area'] ?? null,
            type: $filters['type'] ?? null,
            cursor: $cursor,
            limit: $limit,
            status: isset($filters['status']) ? ItemStatusEnum::from($filters['status']) : null,
        ));
    }
}
