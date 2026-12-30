<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Data\ProposeBrainChangeData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Exceptions\ContractException;
use App\Exceptions\NativeAuthorityRefusedException;
use App\Models\ApiKey;
use App\Models\Proposal;
use App\Notifications\ProposalOpenedNotification;
use App\Services\ActivityEventLoggerService;
use App\Services\ContractAuditService;
use App\Services\NativePublishingPolicyService;
use App\Services\NotifyOrganisationUsersService;
use App\Services\ProposalQueryService;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\Access\AccessAuthorityLockService;

/** Groups checked native creates under one review and publishes all of them in one transaction. */
final readonly class ProposeNativeBatchAction
{
    public const int MAX_DOCUMENTS = 10;

    public const int MAX_BODY_BYTES = 256 * 1024;

    private const int REVIEW_DAYS = 30;

    private const int TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private ProposeBrainChangeAction $propose,
        private NativePublishingPolicyService $policy,
        private PublishNativeProposalAction $publish,
        private ActivityEventLoggerService $activity,
    ) {}

    /**
     * @template TResult
     *
     * @param  non-empty-list<ProposeBrainChangeData>  $documents
     * @param  (Closure(non-empty-list<Proposal>): TResult)|null  $prepareResult  Reads necessary for the caller's result must succeed before commit.
     * @return ($prepareResult is null ? non-empty-list<Proposal> : TResult)
     */
    public function execute(
        PerimeterData $perimeter,
        ApiKey $key,
        #[\SensitiveParameter] array $documents,
        ?string $requestId = null,
        ?Closure $prepareResult = null,
    ): mixed {
        if (count($documents) > self::MAX_DOCUMENTS) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The native batch contains too many documents.');
        }
        foreach ($documents as $document) {
            if ($document->action !== ProposalActionEnum::Create || $document->target !== 'native' || $document->sourceId !== null) {
                throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A batch accepts native creates only.');
            }
        }

        $paths = array_map(fn (ProposeBrainChangeData $document): string => $document->pathFor(true), $documents);
        if (count(array_unique($paths)) !== count($paths)) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Each document in the batch needs a distinct native path.');
        }
        if (array_sum(array_map(fn (ProposeBrainChangeData $document): int => strlen($document->body ?? ''), $documents)) > self::MAX_BODY_BYTES) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Batch Markdown must total at most 256 KiB.');
        }

        $digest = $requestId === null ? null
            : hash_hmac('sha256', json_encode($documents, JSON_THROW_ON_ERROR), (string) config('app.key'));
        $connection = DB::connection();
        AccessAuthorityLockService::assertCommittedIsolation($connection);
        $store = function () use ($connection, $perimeter, $key, $documents, $requestId, $digest): array {
            // Acquire the fence before any consistent read establishes an older snapshot.
            AccessAuthorityLockService::acquire($connection);
            $this->policy->lockCredential($key);
            if ($requestId !== null && $digest !== null) {
                $replay = $this->replay($perimeter, $key, $requestId, $digest);
                if ($replay !== null) {
                    return [$replay, false];
                }
            }

            $proposals = [];
            foreach ($documents as $index => $document) {
                try {
                    $proposals[] = $this->propose->execute($perimeter, $key, $document, 'mcp', shouldDeferNativePublication: true);
                } catch (ContractException $exception) {
                    if ($exception instanceof NativeAuthorityRefusedException) {
                        throw new NativeAuthorityRefusedException('documents.'.$index.': ');
                    }

                    throw new ContractException($exception->errorCode, 'documents.'.$index.': '.$exception->getMessage());
                }
            }

            $head = $proposals[0];
            $batchId = $head->id;
            $review = null;
            foreach ($proposals as $proposal) {
                $reason = (string) $proposal->getAttribute('native_routing_reason');
                if ($reason === NativePublishingPolicyService::GOVERNING_REQUIRES_REVIEW) {
                    $review = $reason;

                    break;
                }

                if (! $this->policy->isDirectReason($reason)) {
                    $review ??= $reason;
                }
            }

            DB::table('proposal_batches')->insert([
                'id' => $batchId,
                'organisation_id' => $head->organisation_id,
                'source_id' => $head->source_id,
                'proposed_by_principal_id' => $head->proposed_by_principal_id,
                'api_key_id' => $key->id,
                'request_id' => $requestId ?? $batchId,
                'status' => $review === null ? ProposalStatusEnum::Accepted->value : ProposalStatusEnum::Open->value,
                'expires_at' => now()->addDays(self::REVIEW_DAYS),
                'submitted_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Read the locked source again without using an earlier MySQL snapshot of its move state.
            $source = $head->source()->lockForUpdate()->firstOrFail();
            foreach ($proposals as $proposal) {
                $reason = (string) $proposal->getAttribute('native_routing_reason');
                $proposal->forceFill([
                    'batch_id' => $batchId,
                    'operation_id' => Str::uuid7()->toString(),
                    // On the review entry, the digest binds the complete ordered request.
                    'operation_digest' => $proposal->id === $batchId ? $digest : null,
                    'native_routing_reason' => $review !== null && ($proposal->id === $batchId || $this->policy->isDirectReason($reason)) ? $review : $reason,
                ])->save();
                if ($review === null) {
                    $this->publish->execute($proposal, $source, $this->policy->currentItem($proposal, $source), directActor: $key);
                }
            }

            return [$proposals, true];
        };

        try {
            [$proposals, $isNew, $result] = $connection->transaction(function () use ($store, $prepareResult): array {
                [$proposals, $isNew] = $store();

                return [$proposals, $isNew, $prepareResult === null ? $proposals : $prepareResult($proposals)];
            }, attempts: self::TRANSACTION_ATTEMPTS);
        } catch (NativeAuthorityRefusedException $exception) {
            $this->activity->proposalAuthorityRefused((string) $key->organisation_id, $perimeter->principalId, $key);

            throw $exception;
        }

        if ($isNew && $proposals[0]->status === ProposalStatusEnum::Open) {
            rescue(fn () => app(NotifyOrganisationUsersService::class)->notifyAboutProposal(
                $proposals[0],
                new ProposalOpenedNotification($proposals[0]),
            ));
        }

        return $result;
    }

    /** @return non-empty-list<Proposal>|null */
    private function replay(PerimeterData $perimeter, ApiKey $key, string $requestId, string $digest): ?array
    {
        $batchId = DB::table('proposal_batches')->where('organisation_id', $key->organisation_id)
            ->where('api_key_id', $key->id)->where('request_id', $requestId)->value('id');
        if (! is_string($batchId)) {
            return null;
        }

        $queries = app(ProposalQueryService::class);
        $head = $queries->findInPerimeter($perimeter, $batchId);
        $proposals = $head?->batch_id === $batchId ? array_values($queries->batchDocuments($perimeter, $head)?->all() ?? []) : [];
        if ($head === null || $proposals === []) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'The proposal is outside your perimeter.');
        }

        if (! hash_equals((string) $head->getRawOriginal('operation_digest'), $digest)) {
            throw new ContractException(ContractErrorCodeEnum::IdempotencyPayloadMismatch, 'This Idempotency-Key was used for a different batch.');
        }

        app(ContractAuditService::class)->record(
            'instituta_propose',
            $perimeter,
            $key,
            array_map(static fn (Proposal $proposal): string => $proposal->id, $proposals),
        );

        return $proposals;
    }
}
