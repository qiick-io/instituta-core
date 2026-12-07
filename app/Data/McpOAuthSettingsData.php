<?php

declare(strict_types=1);

namespace App\Data;

/** The instance administrator's choice to allow OAuth clients. */
final readonly class McpOAuthSettingsData
{
    public function __construct(public bool $isAllowed) {}
}
