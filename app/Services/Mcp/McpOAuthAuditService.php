<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\User;
use App\Services\ActivityEventLoggerService;
use Illuminate\Contracts\Auth\Authenticatable;
use Qiick\McpOAuth\Contracts\AuditLoggerContract;

/** Records OAuth changes on the same connection as the package transaction. */
final readonly class McpOAuthAuditService implements AuditLoggerContract
{
    public function __construct(private ActivityEventLoggerService $audit) {}

    /** @param array<string, scalar|list<scalar>|null> $properties */
    public function record(string $event, ?Authenticatable $causer, ?string $grantId, array $properties): void
    {
        $user = $causer instanceof User ? $causer : null;
        $isAdminSwitch = in_array($event, ['mcp_oauth_enabled', 'mcp_oauth_disabled'], true);

        $this->audit->logDurably(
            $isAdminSwitch ? 'settings' : 'mcp',
            $event,
            match ($event) {
                'mcp_oauth_enabled' => 'AI client OAuth connections enabled',
                'mcp_oauth_disabled' => 'AI client OAuth connections disabled',
                default => ucfirst(str_replace('_', ' ', $event)),
            },
            causer: $user,
            properties: [
                ...$properties,
                ...($grantId === null ? [] : ['grant_id' => $grantId]),
                ...($user === null ? [] : ['user_public_id' => $user->public_id]),
            ],
        );
    }
}
