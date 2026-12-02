<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Mcp\Support\HttpBrainContext;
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
#[Description('The authenticated principal and the scope and limits of this connection.')]
class InstitutaIdentityResource extends Resource
{
    public function __construct(private readonly HttpBrainContext $brain) {}

    public function handle(): Response
    {
        return $this->brain->resourceJson($this->brain->contract()->scopes($this->brain->perimeter(), $this->brain->apiKey()));
    }
}
