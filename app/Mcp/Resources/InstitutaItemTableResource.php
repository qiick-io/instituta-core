<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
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
 * One structured table and its rows inside a visible item.
 */
#[Name('item-table')]
#[MimeType('application/json')]
#[Description('A page of rows inside a visible structured table. Follow next_uri to read more.')]
class InstitutaItemTableResource extends Resource implements HasUriTemplate
{
    public function __construct(private readonly HttpBrainContext $brain) {}

    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('instituta://items/{reference}/tables/{table_key}');
    }

    public function handle(Request $request): Response
    {
        $reference = (string) $request->get('reference');
        [$tableKey, $cursor] = array_pad(explode('?cursor=', (string) $request->get('table_key'), 2), 2, null);
        if ($cursor !== null && ! Str::isUuid($cursor)) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('The table cursor is invalid.'));
        }

        try {
            $table = $this->brain->contract()->table(
                $this->brain->perimeter(),
                $this->brain->apiKey(),
                rawurldecode($reference),
                rawurldecode((string) $tableKey),
                cursor: $cursor,
            );
        } catch (ContractException $exception) {
            return Response::error($exception->errorCode->mcpText($exception->getMessage()));
        }

        if ($table === null) {
            return Response::error(ContractErrorCodeEnum::NotFound->mcpText('Table not found.'));
        }

        $next = $table['next_cursor'] ?? null;
        $table['next_uri'] = is_string($next) ? 'instituta://items/'.$reference.'/tables/'.$tableKey.'?cursor='.$next : null;

        return $this->brain->resourceJson($table);
    }
}
