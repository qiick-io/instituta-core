<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Mcp\Support\HttpBrainContext;
use App\Services\Mcp\McpCredentialGuidanceService;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

/**
 * The authenticated principal and the scope and limits of this connection.
 */
#[Name('identity')]
#[Uri('instituta://me')]
#[MimeType('application/json')]
#[Description('The authenticated principal, the scope and products of this connection, and in limits what it cannot do and how to change that.')]
class InstitutaIdentityResource extends Resource
{
    public function __construct(private readonly HttpBrainContext $brain, private readonly McpCredentialGuidanceService $guidance) {}

    public function handle(): Response
    {
        $perimeter = $this->brain->perimeter();
        $key = $this->brain->apiKey();

        return $this->brain->resourceJson([...$this->brain->contract()->scopes($perimeter, $key), 'limits' => $this->guidance->limits($perimeter, $key)]);
    }
}
