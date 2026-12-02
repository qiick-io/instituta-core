<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use Laravel\Mcp\Support\UriTemplate;

/**
 * Advertises optional query arguments and lets the MCP router match the page path separately.
 */
final class McpPageUriTemplate extends UriTemplate
{
    /** @param list<string> $queryParameters */
    public function __construct(string $pagePath, private readonly array $queryParameters)
    {
        parent::__construct($pagePath.'/{cursor}');
    }

    /** @return array<string, string>|null */
    public function match(string $uri): ?array
    {
        return parent::match(explode('?', $uri, 2)[0]);
    }

    public function __toString(): string
    {
        return parent::__toString().'{?'.implode(',', $this->queryParameters).'}';
    }
}
