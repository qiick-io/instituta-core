<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Enums\QuotaMetricEnum;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Models\ApiKey;
use App\Models\ContractCall;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

/**
 * Appends contract_calls audit rows (never content or secrets).
 */
final class ContractAuditService
{
    public function __construct(
        private readonly QuotaEnforcementService $quotas = new QuotaEnforcementService,
        private readonly PerimeterScopeColumnsService $scopeColumns = new PerimeterScopeColumnsService,
    ) {}

    /**
     * Read bookkeeping runs after the snapshot releases its locks. Database failures
     * are reported independently of the read result. Configured quota refusals still propagate.
     *
     * @param  list<string>|null  $itemIds
     */
    public function recordRead(
        string $toolOrEndpoint,
        PerimeterData $perimeter,
        ?ApiKey $apiKey = null,
        ?array $itemIds = null,
        ?int $tokenEstimate = null,
    ): void {
        $record = function () use ($toolOrEndpoint, $perimeter, $apiKey, $itemIds, $tokenEstimate): void {
            try {
                $this->record($toolOrEndpoint, $perimeter, $apiKey, $itemIds, $tokenEstimate, shouldLockCredential: true);
            } catch (PDOException|McpDatabaseTimeoutException $exception) {
                Log::error('brain.contract_read_served_without_audit', ['tool_or_endpoint' => $toolOrEndpoint]);
                report($exception);
            }
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($record);

            return;
        }

        $record();
    }

    /**
     * @param  list<string>|null  $itemIds
     */
    public function record(
        string $toolOrEndpoint,
        PerimeterData $perimeter,
        ?ApiKey $apiKey = null,
        ?array $itemIds = null,
        ?int $tokenEstimate = null,
        bool $shouldLockCredential = false,
    ): ContractCall {
        [$organisationId, $companyId, $productId] = $this->scopeColumns->columnsFor($perimeter);

        return DB::transaction(function () use ($toolOrEndpoint, $perimeter, $apiKey, $itemIds, $tokenEstimate, $shouldLockCredential, $organisationId, $companyId, $productId): ContractCall {
            if ($shouldLockCredential) {
                app(CredentialLockService::class)->share($perimeter->principalId, $apiKey?->id);
            }

            // InnoDB takes parent foreign-key locks on insert. Take them before quota
            // locks, as feedback and lesson writers do, and roll back both on refusal.
            $call = ContractCall::query()->create([
                'principal_id' => $perimeter->principalId,
                'api_key_id' => $apiKey?->id,
                'agent_session_id' => null,
                'tool_or_endpoint' => $toolOrEndpoint,
                'scope_type' => $perimeter->scopeType,
                'scope_id' => $perimeter->scopeId,
                'organisation_id' => $organisationId,
                'company_id' => $companyId,
                'product_id' => $productId,
                'item_ids' => $itemIds,
                'token_estimate' => $tokenEstimate,
                'called_at' => now(),
            ]);

            if ($organisationId !== null && $organisationId !== '') {
                $this->quotas->consume(
                    organisationId: $organisationId,
                    metric: QuotaMetricEnum::ContractCalls,
                    companyId: $companyId,
                );
            }

            return $call;
        }, attempts: 3);
    }
}
