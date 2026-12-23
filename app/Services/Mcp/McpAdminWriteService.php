<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Data\IdempotencyKeyData;
use App\Data\McpReviewActorData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Models\McpAdminChange;
use App\Models\Organisation;
use App\Services\ContractAuditService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Runs one admin change over MCP (#796): the change, its activity entry and its retry binding commit
 * together or not at all. The credential and organisation rows are locked first, in the order client
 * offboarding takes them, and the creator's access is checked again on what those locks return.
 */
final readonly class McpAdminWriteService
{
    private const int TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private McpAdminAccessService $access,
        private McpActingCredentialService $credentials,
        private ContractAuditService $contractCalls,
    ) {}

    /**
     * @template TResult of array<string, mixed>
     *
     * @param  Closure(McpReviewActorData): array{0: TResult, 1: string|null}  $write  Returns the result and the ID of a created record.
     * @param  Closure(McpReviewActorData, string|null): TResult  $replay  The current state of what the earlier call with this key changed.
     * @param  Closure(TResult): void  $audit
     * @return TResult
     *
     * @throws ContractException
     */
    public function run(string $tool, McpReviewActorData $original, ?IdempotencyKeyData $idempotency, Closure $write, Closure $replay, Closure $audit): array
    {
        // Read before the transaction, so its first statement is the lock and every later read sees what an
        // overlapping call committed. Otherwise a parallel retry would miss the record it repeats.
        $ownerChain = $this->credentials->ownerChain($original->key);

        try {
            return DB::transaction(function () use ($ownerChain, $tool, $original, $idempotency, $write, $replay, $audit): array {
                // Calls of one credential wait for each other here, so a retry sees the first result.
                $this->credentials->lock($original->key, $ownerChain);
                Organisation::query()->lockForUpdate()->findOrFail($original->key->organisation_id);
                $actor = $this->access->actor($original->key, $original->keyPerimeter, ApiKeyScopeEnum::AdminWrite);
                $earlier = $idempotency === null ? null : McpAdminChange::query()
                    ->where('api_key_id', $actor->key->id)->where('idempotency_key', $idempotency->key)->lockForUpdate()->first();

                if ($earlier !== null && ! hash_equals((string) $earlier->idempotency_fingerprint, $idempotency->fingerprint)) {
                    throw new ContractException(ContractErrorCodeEnum::IdempotencyPayloadMismatch, 'This Idempotency-Key was used for a different request.');
                }

                [$result, $recordId] = $earlier === null ? $write($actor) : [$replay($actor, $earlier->record_id), null];

                if ($earlier === null && ($idempotency !== null || $recordId !== null)) {
                    (new McpAdminChange)->forceFill([
                        'organisation_id' => $actor->key->organisation_id,
                        'api_key_id' => $actor->key->id,
                        'idempotency_key' => $idempotency?->key,
                        'idempotency_fingerprint' => $idempotency?->fingerprint,
                        'record_id' => $recordId,
                    ])->save();
                }

                $this->contractCalls->record($tool, $actor->keyPerimeter, $actor->key, []);
                $audit($result);

                return $result;
            }, self::TRANSACTION_ATTEMPTS);
        } catch (AuthorizationException|HttpExceptionInterface) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'The person who created this key cannot make this change in Instituta.');
        }
    }
}
