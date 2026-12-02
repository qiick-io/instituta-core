<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Preserves the API-key error response while the OAuth middleware counts authentication failures.
 */
final class McpApiKeyAuthenticationException extends HttpException
{
    public function __construct(private readonly Response $response)
    {
        parent::__construct($response->getStatusCode(), headers: $response->headers->all());
    }

    public function render(): Response
    {
        return $this->response;
    }
}
