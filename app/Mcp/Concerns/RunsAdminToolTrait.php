<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Data\McpReviewActorData;
use App\Mcp\Support\HttpBrainContext;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\Mcp\McpActingCredentialService;
use App\Services\Mcp\McpAdminAccessService;

/** The review gate for an owner of the whole organisation, with an audit entry of its own (#789, #796). */
trait RunsAdminToolTrait
{
    use RunsReviewToolTrait;

    /** @var array<string, mixed> IDs, enums and known setting keys of the call. Never submitted text. */
    private array $auditedDetails = [];

    protected function actor(HttpBrainContext $brain): McpReviewActorData
    {
        return app(McpAdminAccessService::class)->actor($brain->apiKey(), $brain->perimeter(), $this->requiredScope());
    }

    /** Counted per key and per creator, so neither another person's key nor a rotated one raises a limit. */
    protected function hitAdminLimit(McpReviewActorData $actor, string $limit, int $maximum, string $refusal, int $decaySeconds = 60): void
    {
        foreach (['key:'.$actor->key->id, 'creator:'.$actor->person->id] as $subject) {
            app(McpActingCredentialService::class)->hitLimit('mcp-admin-'.$limit.':'.$subject, $maximum, $refusal, $decaySeconds);
        }
    }

    /** Names the credential, its creator and what was asked for, and never what was returned or submitted. */
    protected function auditCall(HttpBrainContext $brain, string $outcome): void
    {
        $key = $brain->apiKey();
        $perimeter = $brain->perimeter();

        app(ActivityEventLoggerService::class)->logDurably('brain', 'admin.mcp_call', 'admin.mcp_call',
            $key->created_by === null ? null : User::withTrashed()->find($key->created_by), [
                'organisation_id' => $key->organisation_id,
                'scope_type' => $perimeter->scopeType->value,
                'scope_id' => $perimeter->scopeId,
                'api_key_id' => $key->id,
                'creator_id' => $key->created_by,
                'principal_id' => $perimeter->principalId,
                'oauth_client_id' => $key->oauth_client_id,
                'tool' => $this->name(),
                ...$this->auditedDetails,
                'outcome' => $outcome,
                'channel' => 'mcp',
            ]);
        $this->hasAudited = $outcome === 'ok';
    }
}
