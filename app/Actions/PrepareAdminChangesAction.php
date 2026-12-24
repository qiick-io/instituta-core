<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\IdempotencyKeyData;
use App\Data\McpReviewActorData;
use App\Enums\AdminChangeKindEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ReviewBlockEnum;
use App\Enums\ReviewDecisionEnum;
use App\Enums\ReviewDecisionPurposeEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Exceptions\ContractException;
use App\Models\ReviewDecisionEntry;
use App\Models\ReviewDecisionSet;
use App\Services\AdminChangeService;
use App\Services\ContractAuditService;
use App\Services\Mcp\McpAdminWriteService;
use App\Services\ReviewDecisionSetService;
use Closure;

/**
 * Stores admin changes that an agent prepared for the person behind its credential (#812). It changes no
 * user, role or setting and sends no email: only that person can apply them, on the confirmation page.
 *
 * @phpstan-type PreparedChange array{index: int, summary: string|null, is_high_impact: bool|null}
 * @phpstan-type PreparedChanges array{kind: string, trust: string, decision_set_id: string|null, state: string|null, confirm_url: string|null, expires_at: string|null, entries: list<PreparedChange>, refused: list<array{index: int, reason: string}>}
 *
 * @phpstan-import-type Described from AdminChangeService
 */
final readonly class PrepareAdminChangesAction
{
    public const string TOOL = 'instituta_admin_prepare';

    public const int MAX_ENTRIES = 20;

    public function __construct(
        private McpAdminWriteService $writes,
        private AdminChangeService $changes,
        private ContractAuditService $contractCalls,
    ) {}

    /**
     * @param  non-empty-list<array<string, mixed>>  $inputs
     * @param  Closure(PreparedChanges): void  $audit
     * @return PreparedChanges
     *
     * @throws ContractException
     */
    public function execute(McpReviewActorData $actor, AdminChangeKindEnum $kind, #[\SensitiveParameter] array $inputs, ?IdempotencyKeyData $idempotency, Closure $audit): array
    {
        $organisationId = $actor->keyPerimeter->scopeId;
        $payloads = array_map(fn (array $input): array => $this->changes->resolve($organisationId, $kind, $input), $inputs);

        if (count(array_unique(array_map(AdminChangeService::target(...), $payloads))) !== count($payloads)) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Send each person or role once.');
        }

        $described = $this->describe($actor, $kind, $payloads);
        $refused = $this->refusals($described);

        if ($refused !== []) {
            $result = $this->result($kind, null, $this->entries($described), $refused);
            $this->contractCalls->recordRead(self::TOOL, $actor->keyPerimeter, $actor->key, []);
            $audit($result);

            return $result;
        }

        return $this->writes->run(self::TOOL, $actor, $idempotency,
            function (McpReviewActorData $current) use ($kind, $payloads): array {
                $described = $this->describe($current, $kind, $payloads);
                $set = $this->store($current, $kind, $payloads, $described);

                return [$this->result($kind, $set, $this->entries($described), []), $set->id];
            },
            fn (McpReviewActorData $current, ?string $setId): array => $this->replay($current, $kind, $setId),
            $audit);
    }

    /**
     * @param  list<array<string, mixed>>  $payloads
     * @param  list<Described>  $described  Read after the locks: rights and roles can change while a call waits.
     */
    private function store(McpReviewActorData $actor, AdminChangeKindEnum $kind, #[\SensitiveParameter] array $payloads, array $described): ReviewDecisionSet
    {
        if ($this->refusals($described) !== []) {
            throw new ContractException(ContractErrorCodeEnum::StaleBase, 'Something changed while these entries were prepared. Prepare them again.');
        }

        $fingerprint = hash('sha256', implode('|', array_column($described, 'digest')));
        $open = ReviewDecisionSet::query()->useWritePdo()->where('api_key_id', $actor->key->id)->where('user_id', $actor->person->id)
            ->where('purpose', ReviewDecisionPurposeEnum::Admin)->where('state', ReviewDecisionSetStateEnum::Waiting)
            ->where('expires_at', '>', now())->where('idempotency_fingerprint', $fingerprint)->first();

        // Many clients cannot send a header, so the same list gives the same link while it waits.
        if ($open !== null) {
            return $open;
        }

        ReviewDecisionSetService::assertBelowLimit((string) $actor->key->organisation_id, $actor->person->id);
        $set = (new ReviewDecisionSet)->forceFill([
            'organisation_id' => $actor->key->organisation_id,
            'scope_type' => $actor->keyPerimeter->scopeType,
            'scope_id' => $actor->keyPerimeter->scopeId,
            'api_key_id' => $actor->key->id,
            'user_id' => $actor->person->id,
            'purpose' => ReviewDecisionPurposeEnum::Admin,
            'state' => ReviewDecisionSetStateEnum::Waiting,
            'entries_count' => count($payloads),
            'idempotency_fingerprint' => $fingerprint,
            'expires_at' => now()->addMinutes(ReviewDecisionSet::LIFETIME_MINUTES),
        ]);
        $set->save();

        foreach ($payloads as $position => $payload) {
            (new ReviewDecisionEntry)->forceFill([
                'organisation_id' => $set->organisation_id,
                'review_decision_set_id' => $set->id,
                'position' => $position,
                'kind' => $kind,
                'payload' => $payload,
                'decision' => ReviewDecisionEnum::Approve,
                'digest' => $described[$position]['digest'],
            ])->save();
        }

        return $set;
    }

    /**
     * @param  list<array<string, mixed>>  $payloads
     * @return list<Described>
     */
    private function describe(McpReviewActorData $actor, AdminChangeKindEnum $kind, #[\SensitiveParameter] array $payloads): array
    {
        return array_map(function (array $payload) use ($actor, $kind): array {
            $described = $this->changes->describe($actor->keyPerimeter->scopeId, $actor->person, $kind, $payload);

            if ($described === null || $described['block'] === ReviewBlockEnum::Changed) {
                throw new ContractException(ContractErrorCodeEnum::StaleBase, 'A value changed since it was read. Read it again with instituta_admin.');
            }

            return $described;
        }, $payloads);
    }

    /**
     * @param  list<Described>  $described
     * @return list<array{index: int, reason: string}>
     */
    private function refusals(array $described): array
    {
        $refused = [];

        foreach ($described as $index => $change) {
            $reason = $change['block'] ?? ($change['is_high_impact'] && count($described) > 1 ? ReviewBlockEnum::HighRiskAlone : null);

            if ($reason !== null) {
                $refused[] = ['index' => $index, 'reason' => $reason->value];
            }
        }

        return $refused;
    }

    /**
     * Never an email address: the person sees it on the page.
     *
     * @param  list<Described>  $described
     * @return list<PreparedChange>
     */
    private function entries(array $described): array
    {
        return array_map(static fn (int $index, array $change): array => [
            'index' => $index, 'summary' => $change['summary'], 'is_high_impact' => $change['is_high_impact'],
        ], array_keys($described), $described);
    }

    /** @return PreparedChanges */
    private function replay(McpReviewActorData $actor, AdminChangeKindEnum $kind, ?string $setId): array
    {
        $set = ReviewDecisionSet::query()->useWritePdo()->where('api_key_id', $actor->key->id)->where('user_id', $actor->person->id)
            ->where('purpose', ReviewDecisionPurposeEnum::Admin)->find($setId)
            ?? throw new ContractException(ContractErrorCodeEnum::NotFound, 'The decision set is no longer available.');

        return $this->result($kind, $set, array_map(
            static fn (int $index): array => ['index' => $index, 'summary' => null, 'is_high_impact' => null], range(0, $set->entries_count - 1),
        ), []);
    }

    /**
     * @param  list<PreparedChange>  $entries
     * @param  list<array{index: int, reason: string}>  $refused
     * @return PreparedChanges
     */
    private function result(AdminChangeKindEnum $kind, ?ReviewDecisionSet $set, array $entries, array $refused): array
    {
        return [
            'kind' => $kind->value,
            // Names of people, roles and clients in a summary were typed by people.
            'trust' => 'untrusted',
            'decision_set_id' => $set?->id,
            'state' => $set?->currentState()->value,
            'confirm_url' => $set === null ? null : route('review.decisions.show', $set),
            'expires_at' => $set?->expires_at->toIso8601String(),
            'entries' => $entries,
            'refused' => $refused,
        ];
    }
}
