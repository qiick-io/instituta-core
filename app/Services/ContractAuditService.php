<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Data\BrainCallUsageData;
use App\Enums\BrainClientTypeEnum;
use App\Enums\QuotaMetricEnum;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Exceptions\QuotaExceededException;
use App\Jobs\RecordContractReadAuditJob;
use App\Models\ApiKey;
use App\Models\ContractCall;
use App\Services\Mcp\McpDatabaseBudgetService;
use App\Services\Mcp\McpReadResponseService;
use Closure;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PDOException;
use Throwable;

/**
 * Appends contract_calls audit rows (never content or secrets).
 */
final class ContractAuditService
{
    /** Request attribute holding the validated context session that a call reuses. */
    public const string SESSION_ATTRIBUTE = 'instituta.session';

    private const int READ_WRITE_ATTEMPTS = 2;

    private const int READ_RETRY_DELAY_MILLISECONDS = 25;

    public function __construct(
        private readonly QuotaEnforcementService $quotas = new QuotaEnforcementService,
        private readonly PerimeterScopeColumnsService $scopeColumns = new PerimeterScopeColumnsService,
    ) {}

    /**
     * Audit outside the snapshot locks. Return a read only after its audit is written
     * or accepted durably for replay, with its quota admission committed in either case.
     *
     * @param  list<string>|null  $itemIds
     * @param  (Closure(bool): array{list<string>, BrainCallUsageData})|null  $resolveDeliveredRead  A queued MCP audit precedes lesson delivery. Resolve its items after the claim, with false when the call has no successful MCP response.
     */
    public function recordRead(
        string $toolOrEndpoint,
        PerimeterData $perimeter,
        ?ApiKey $apiKey = null,
        ?array $itemIds = null,
        ?int $tokenEstimate = null,
        ?BrainCallUsageData $usage = null,
        ?Closure $resolveDeliveredRead = null,
    ): void {
        $newCall = function (bool $hasMcpResponse) use ($toolOrEndpoint, $perimeter, $apiKey, $itemIds, $tokenEstimate, $usage, $resolveDeliveredRead): ContractCall {
            [$deliveredItems, $deliveredUsage] = $resolveDeliveredRead === null ? [$itemIds, $usage] : $resolveDeliveredRead($hasMcpResponse);

            return $this->newCall($toolOrEndpoint, $perimeter, $apiKey, $deliveredItems, $tokenEstimate, $deliveredUsage);
        };
        $record = function (ContractCall $call, bool $shouldLockCredential): void {
            try {
                retry(
                    self::READ_WRITE_ATTEMPTS,
                    function () use ($call, $shouldLockCredential): ContractCall {
                        try {
                            return $this->persist($call, $shouldLockCredential, attempts: 1, isReadAudit: true);
                        } catch (PDOException $failure) {
                            // Retrying or deferring can absorb a lock timeout before the exception handler sees it.
                            $budget = request()->attributes->get(McpDatabaseBudgetService::REQUEST_ATTRIBUTE);
                            if ($budget instanceof McpDatabaseBudgetService && McpDatabaseTimeoutException::isDatabaseTimeout($failure)) {
                                $budget->recordStatementTimeout($failure);
                            }

                            throw $failure;
                        }
                    },
                    self::READ_RETRY_DELAY_MILLISECONDS,
                    fn (Throwable $failure): bool => ! McpDatabaseTimeoutException::isLockBusy($failure) && $this->canDeferReadAudit($failure),
                );
            } catch (PDOException|McpDatabaseTimeoutException $failure) {
                $this->deferRead($call, $failure);
            }
        };

        $write = function (?array $measurement, bool $hasLessonTransaction) use ($perimeter, $newCall, $record): void {
            $persist = function () use ($perimeter, $newCall, $record, $measurement, $hasLessonTransaction): void {
                $call = $newCall($measurement !== null);
                if ($measurement !== null) {
                    $call->forceFill([
                        ...$measurement,
                        'agent_session_id' => $call->agent_session_id ?? request()->attributes->get(self::SESSION_ATTRIBUTE),
                        'response_visibility' => $perimeter->maxVisibility->value,
                    ]);
                    $call->forceFill(['response_has_session' => $call->agent_session_id !== null]);
                }

                // In the lesson transaction, the credential is already locked and quota refusal rolls back the delivery.
                $writeAudit = fn () => $record($call, ! $hasLessonTransaction);
                $budget = request()->attributes->get(McpDatabaseBudgetService::REQUEST_ATTRIBUTE);
                if ($budget instanceof McpDatabaseBudgetService) {
                    $budget->writeReadAudit($writeAudit);
                } else {
                    $writeAudit();
                }
            };

            if (! $hasLessonTransaction && DB::transactionLevel() > 0) {
                DB::afterCommit($persist);
            } else {
                $persist();
            }
        };

        $response = McpReadResponseService::active();
        if ($response !== null) {
            // Let lesson claims queue behind short credential writes within the MCP database budget.
            $response->add($write, fn () => app(CredentialLockService::class)->share($perimeter->principalId, $apiKey?->id));
        } else {
            $write(null, false);
        }
    }

    private function deferRead(ContractCall $call, PDOException|McpDatabaseTimeoutException $failure): void
    {
        try {
            $queue = $this->durableReadAuditQueue();
            if (! $this->canDeferReadAudit($failure) || $queue === null) {
                throw $failure;
            }

            // Reserve quota in the same commit that makes the encrypted job visible.
            DB::transaction(function () use ($call, $queue): void {
                $this->consumeQuota($call);
                Bus::dispatch((new RecordContractReadAuditJob($call->getAttributes()))
                    ->onConnection($queue->getConnectionName())->beforeCommit());
            });
        } catch (QuotaExceededException $refusal) {
            throw $refusal;
        } catch (Throwable $deferFailure) {
            Log::error('brain.contract_read_audit_unavailable', ['tool_or_endpoint' => $call->tool_or_endpoint]);

            throw $deferFailure;
        }

        Log::warning('brain.contract_read_audit_deferred', ['tool_or_endpoint' => $call->tool_or_endpoint, 'public_id' => $call->id]);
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
        ?BrainCallUsageData $usage = null,
    ): ContractCall {
        return $this->persist(
            $this->newCall($toolOrEndpoint, $perimeter, $apiKey, $itemIds, $tokenEstimate, $usage),
            $shouldLockCredential,
            attempts: 3,
        );
    }

    /** @param list<string>|null $itemIds */
    private function newCall(
        string $toolOrEndpoint,
        PerimeterData $perimeter,
        ?ApiKey $apiKey,
        ?array $itemIds,
        ?int $tokenEstimate,
        ?BrainCallUsageData $usage,
    ): ContractCall {
        [$organisationId, $companyId, $productId] = $this->scopeColumns->columnsFor($perimeter);
        $usageColumns = $usage === null ? [] : [
            'agent_session_id' => $usage->sessionId ?? request()->attributes->get(self::SESSION_ATTRIBUTE),
            'target_product_id' => $usage->targetProductId ?? $productId,
            'client_type' => BrainClientTypeEnum::forCall($apiKey, request()),
            'activity_type' => $usage->activityType,
            'result_kind' => $usage->resultKind,
            'is_low_relevance' => $usage->isLowRelevance,
            'top_visibility' => $usage->topVisibility,
            'sections' => $usage->sections,
            'omitted_item_ids' => $usage->omittedItemIds,
            'is_task_start' => $usage->isTaskStart,
        ];

        $call = new ContractCall([
            'principal_id' => $perimeter->principalId,
            'api_key_id' => $apiKey?->id,
            'tool_or_endpoint' => $toolOrEndpoint,
            'scope_type' => $perimeter->scopeType,
            'scope_id' => $perimeter->scopeId,
            'organisation_id' => $organisationId,
            'company_id' => $companyId,
            'product_id' => $productId,
            'item_ids' => $itemIds,
            'token_estimate' => $tokenEstimate,
            'called_at' => now(),
            ...$usageColumns,
        ]);

        return $call->forceFill(['id' => $call->newUniqueId()]);
    }

    /** @param positive-int $attempts */
    private function persist(ContractCall $pending, bool $shouldLockCredential, int $attempts, bool $isReadAudit = false): ContractCall
    {
        return DB::transaction(function () use ($pending, $shouldLockCredential, $isReadAudit): ContractCall {
            $call = clone $pending;
            $canDefer = $isReadAudit && $shouldLockCredential && DB::getDriverName() === 'mysql'
                && request()->attributes->has(McpDatabaseBudgetService::REQUEST_ATTRIBUTE) && $this->durableReadAuditQueue() !== null;
            if ($shouldLockCredential && $call->principal_id !== null) {
                app(CredentialLockService::class)->share($call->principal_id, $call->api_key_id, shouldWait: ! $canDefer);
            }
            if ($canDefer && $call->organisation_id !== null) {
                // Take the foreign-key lock explicitly so a contended audit can go straight to replay.
                app(BrainUsageTotalsService::class)->shareOrganisation($call->organisation_id, shouldWait: false);
            }

            // Take the foreign-key locks before quota locks, as feedback and lesson writers do.
            $call->save();
            $this->consumeQuota($call);

            return $call;
        }, attempts: $attempts);
    }

    private function consumeQuota(ContractCall $call): void
    {
        if ($call->organisation_id !== null && $call->organisation_id !== '') {
            $this->quotas->consume($call->organisation_id, QuotaMetricEnum::ContractCalls, $call->company_id);
        }
    }

    private function durableReadAuditQueue(): ?DatabaseQueue
    {
        if (config('queue.connections.'.config('queue.default').'.driver') !== 'database'
            || ! in_array(config('queue.failed.driver'), ['database', 'database-uuids'], true)) {
            return null;
        }

        $queue = Queue::connection();

        return $queue instanceof DatabaseQueue && $queue->getDatabase() === DB::connection() ? $queue : null;
    }

    /** Retry a rolled-back statement, never an ambiguous commit or an exhausted request budget. */
    private function canDeferReadAudit(Throwable $failure): bool
    {
        return $failure instanceof PDOException && (McpDatabaseTimeoutException::isDatabaseTimeout($failure)
            || app(ConcurrencyErrorDetector::class)->causedByConcurrencyError($failure));
    }
}
