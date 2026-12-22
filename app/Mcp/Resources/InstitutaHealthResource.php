<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Brain\Enums\RoleEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Mcp\Support\HttpBrainContext;
use App\Services\BrainHealthService;
use App\Services\ContractAuditService;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

/**
 * Known sync, link and review issues visible to owners of the current scope.
 */
#[Name('brain-health')]
#[Uri('instituta://health')]
#[MimeType('application/json')]
#[Description('Known sync, link and review issues visible to owners of the current scope.')]
class InstitutaHealthResource extends Resource
{
    public function __construct(private readonly HttpBrainContext $brain) {}

    public function handle(BrainHealthService $health, ContractAuditService $audit): Response
    {
        $perimeter = $this->brain->perimeter();

        if ($perimeter->role !== RoleEnum::Owner) {
            return Response::error(ContractErrorCodeEnum::Forbidden->mcpText('Brain health is for owner keys.'));
        }

        $audit->recordRead('instituta_health', $perimeter, $this->brain->apiKey(), []);

        return $this->brain->resourceJson($health->check($perimeter));
    }
}
