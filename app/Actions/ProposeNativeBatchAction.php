<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Data\ProposeBrainChangeData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Exceptions\ContractException;
use App\Models\ApiKey;
use App\Models\Proposal;
use App\Notifications\ProposalOpenedNotification;
use App\Services\ActivityEventLoggerService;
use App\Services\NativePublishingPolicyService;
use App\Services\NotifyOrganisationUsersService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Groups checked native creates under one review and publishes all of them in one transaction. */
final readonly class ProposeNativeBatchAction
{
    public const int MAX_DOCUMENTS = 10;

    public const int MAX_BODY_BYTES = 256 * 1024;

    private const int REVIEW_DAYS = 30;

    public function __construct(
        private ProposeBrainChangeAction $propose,
        private NativePublishingPolicyService $policy,
        private PublishNativeProposalAction $publish,
        private ActivityEventLoggerService $activity,
    ) {}

    /**
     * @param  non-empty-list<ProposeBrainChangeData>  $documents
     * @return non-empty-list<Proposal>
     */
    public function execute(PerimeterData $perimeter, ApiKey $key, #[\SensitiveParameter] array $documents): array
    {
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

        $proposals = DB::transaction(function () use ($perimeter, $key, $documents): array {
            $proposals = [];
            foreach ($documents as $index => $document) {
                try {
                    $proposals[] = $this->propose->execute($perimeter, $key, $document, 'mcp', shouldDeferNativePublication: true);
                } catch (InvalidArgumentException $exception) {
                    throw new ContractException(ContractException::codeOf($exception), 'documents.'.$index.': '.$exception->getMessage());
                }
            }

            $head = $proposals[0];
            $batchId = $head->id;
            $review = null;
            foreach ($proposals as $proposal) {
                $reason = (string) $proposal->getAttribute('native_routing_reason');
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
                'request_id' => $batchId,
                'status' => $review === null ? ProposalStatusEnum::Accepted->value : ProposalStatusEnum::Open->value,
                'expires_at' => now()->addDays(self::REVIEW_DAYS),
                'submitted_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $source = $head->source()->useWritePdo()->firstOrFail();
            foreach ($proposals as $proposal) {
                $reason = (string) $proposal->getAttribute('native_routing_reason');
                $proposal->forceFill([
                    'batch_id' => $batchId,
                    'operation_id' => Str::uuid7()->toString(),
                    'native_routing_reason' => $review !== null && $this->policy->isDirectReason($reason) ? $review : $reason,
                ])->save();
                if ($review === null) {
                    $this->publish->execute($proposal, $source, $this->policy->currentItem($proposal, $source));
                    $this->activity->proposalPublishedDirectly($proposal, $key);
                }
            }

            return $proposals;
        });

        if ($proposals[0]->status === ProposalStatusEnum::Open) {
            rescue(fn () => app(NotifyOrganisationUsersService::class)->notifyAboutProposal(
                $proposals[0],
                new ProposalOpenedNotification($proposals[0]),
            ));
        }

        return $proposals;
    }
}
