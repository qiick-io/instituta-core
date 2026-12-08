<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\TrustLevelEnum;
use App\Data\McpSourceActorData;
use App\Data\SourceTrustConfirmationData;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Models\Source;
use App\Services\Mcp\McpSourceManagementService;

/**
 * Trust and personal data arguments of the MCP source tools. Lowering trust applies at once for a
 * creator with the trust permission. A trust increase or any personal data change is only recorded
 * as a request, because applying it needs a person's step-up confirmation in the web UI.
 */
final readonly class ApplyMcpSourcePolicyAction
{
    public function __construct(
        private McpSourceManagementService $sources,
        private RequestSourcePolicyChangeAction $request,
        private SetSourceTrustAction $setTrust,
    ) {}

    /**
     * @return list<string> The kinds of change recorded for a person to confirm.
     *
     * @throws ContractException When the creator may not lower this source's trust.
     */
    public function execute(McpSourceActorData $actor, Source $source, ?TrustLevelEnum $trust, ?bool $allowsPersonalData): array
    {
        $pending = [];
        $source->refresh();
        $current = $source->maximum_trust_level;

        if ($trust !== null && $trust !== $current) {
            if ($current->cappedBy($trust) !== $trust) {
                $this->request->execute($actor, $source, trust: $trust);
                $pending[] = 'trust';
            } elseif (! $this->sources->allows($actor, 'manageTrust', [$source, $actor->personPerimeter])) {
                throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Lowering trust needs the source trust permission on the person who created this key.');
            } else {
                $this->sources->asPerson($actor, fn () => $this->setTrust->execute($source, $trust, new SourceTrustConfirmationData(
                    $actor->person, $source->trustConfigurationFingerprint(), isConfirmed: false, hasConfirmedPassword: false, sourceName: null,
                )));
                $this->sources->log($actor, 'source.trust_lowered', $source, ['from' => $current->value, 'to' => $trust->value]);
            }
        }

        if ($allowsPersonalData !== null && $allowsPersonalData !== ($source->personal_data_consent_id !== null)) {
            $this->request->execute($actor, $source, allowsPersonalData: $allowsPersonalData);
            $pending[] = 'personal_data';
        }

        return $pending;
    }
}
