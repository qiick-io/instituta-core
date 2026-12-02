<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Enums\ContractErrorCodeEnum;
use App\Mcp\Support\HttpBrainContext;
use App\Services\BrainWriteGateService;
use App\Services\ProposalQueryService;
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
 * Proposal summaries in your perimeter. Use first for the first page, then next_cursor.
 */
#[Name('proposals')]
#[MimeType('application/json')]
#[Description('Proposal summaries in your perimeter. Use first for the first page, then next_cursor.')]
class InstitutaProposalsResource extends Resource implements HasUriTemplate
{
    public function __construct(private readonly HttpBrainContext $brain) {}

    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('instituta://proposals/page/{cursor}');
    }

    public function handle(Request $request, BrainWriteGateService $writeGate, ProposalQueryService $proposals): Response
    {
        $perimeter = $this->brain->perimeter();
        $apiKey = $this->brain->apiKey();
        $refusal = $writeGate->refusal($apiKey, $perimeter, 'mcp');

        if ($refusal !== null) {
            return Response::error($refusal->errorCode->mcpText($refusal->getMessage()));
        }

        $cursor = $request->get('cursor');

        if ($cursor !== 'first' && (! is_string($cursor) || ! Str::isUuid($cursor))) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('cursor must be first or a valid UUID.'));
        }

        return $this->brain->resourceJson($proposals->list($perimeter, $apiKey, null, 'mcp', $cursor === 'first' ? null : $cursor));
    }
}
