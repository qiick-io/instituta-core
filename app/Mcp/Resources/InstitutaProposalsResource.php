<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Enums\ProposalStatusEnum;
use App\Mcp\Support\HttpBrainContext;
use App\Mcp\Support\McpPageUriTemplate;
use App\Services\BrainWriteGateService;
use App\Services\ProposalQueryService;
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
        return new McpPageUriTemplate('instituta://proposals/page', ['status', 'limit']);
    }

    public function handle(Request $request, BrainWriteGateService $writeGate, ProposalQueryService $proposals): Response
    {
        $perimeter = $this->brain->perimeter();
        $apiKey = $this->brain->apiKey();
        $refusal = $writeGate->refusal($apiKey, $perimeter, 'mcp');

        if ($refusal !== null) {
            return Response::error($refusal->errorCode->mcpText($refusal->getMessage()));
        }

        return $this->brain->readPage($request, [
            'status' => ['string', 'in:'.implode(',', array_column(ProposalStatusEnum::cases(), 'value'))],
        ], fn (?string $cursor, int $limit, array $filters): array => $proposals->list(
            $perimeter,
            $apiKey,
            isset($filters['status']) ? ProposalStatusEnum::from($filters['status']) : null,
            'mcp',
            $cursor,
            $limit,
        ));
    }
}
