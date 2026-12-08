<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\TrustLevelEnum;
use App\Data\McpSourceActorData;
use App\Models\Source;
use App\Models\SourcePolicyRequest;
use App\Services\Mcp\McpSourceManagementService;

/**
 * Records a trust increase or personal data change an API key asked for. It never changes the
 * source: a person with the dedicated permission confirms it with the usual step-up in the web UI.
 */
final readonly class RequestSourcePolicyChangeAction
{
    public function __construct(private McpSourceManagementService $sources) {}

    public function execute(McpSourceActorData $actor, Source $source, ?TrustLevelEnum $trust = null, ?bool $allowsPersonalData = null): SourcePolicyRequest
    {
        $kind = $trust !== null ? SourcePolicyRequest::KIND_TRUST : SourcePolicyRequest::KIND_PERSONAL_DATA;

        $request = SourcePolicyRequest::query()->updateOrCreate(
            ['source_id' => $source->id, 'kind' => $kind],
            [
                'organisation_id' => $source->organisation_id,
                'trust_level' => $trust,
                'allows_personal_data' => $trust === null ? $allowsPersonalData : null,
                'api_key_id' => $actor->key->id,
            ],
        );

        $this->sources->log($actor, 'source.policy_requested', $source, [
            'kind' => $kind,
            'trust_level' => $trust?->value,
            'allows_personal_data' => $request->allows_personal_data,
        ]);

        return $request;
    }
}
