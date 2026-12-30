<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\McpReviewActorData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Exceptions\ContractException;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\ReviewDecisionSet;
use App\Services\Authorization\BrainAuthorizationMemoService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\BrainRequestScopeService;
use App\Services\GapReviewDecisionService;
use App\Services\Mcp\McpActingCredentialService;
use App\Services\Mcp\McpGapReviewService;
use App\Services\Mcp\McpReviewAccessService;
use App\Services\NativePublishingPolicyService;
use App\Services\ReviewDecisionSetService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Qiick\Access\AccessAuthorityLockService;

/** Makes the pinned set confirmable once its accepted gaps pass live checks in bounded chunks. */
final readonly class ValidatePreparedGapDecisionsAction
{
    private const int CHUNK_SIZE = 20;

    public function __construct(
        private McpActingCredentialService $credentials,
        private BrainRequestScopeService $scopes,
        private McpReviewAccessService $access,
        private BrainPerimeterActorResolverService $actors,
        private NativePublishingPolicyService $publishing,
        private McpGapReviewService $gaps,
        private GapReviewDecisionService $decisions,
        private NotifyPreparedDecisionsAction $notify,
    ) {}

    /** Returns true when another chunk is needed. A retry resumes from the committed position. */
    public function execute(string $setId): bool
    {
        $set = ReviewDecisionSet::query()->useWritePdo()->find($setId);
        if ($set?->state !== ReviewDecisionSetStateEnum::Preparing) {
            return false;
        }

        $connection = DB::connection();
        AccessAuthorityLockService::assertCommittedIsolation($connection);

        return $connection->transaction(function () use ($connection, $set): bool {
            AccessAuthorityLockService::acquire($connection);
            try {
                $requestedKey = $set->apiKey()->useWritePdo()->first();
                $key = $requestedKey === null ? null : $this->credentials->lock($requestedKey);
            } catch (ContractException) {
                $key = null;
            }

            Organisation::query()->lockForUpdate()->findOrFail($set->organisation_id);
            BrainAuthorizationMemoService::advance(request());
            $locked = ReviewDecisionSet::query()->lockForUpdate()->find($set->id);
            if ($locked?->state !== ReviewDecisionSetStateEnum::Preparing) {
                return false;
            }

            try {
                $actor = $key === null ? null : $this->actor($locked, $key);
                $binding = $actor === null ? null : $this->publishing->binding($actor->key);
            } catch (InvalidArgumentException) {
                $actor = $binding = null;
            }

            if ($actor === null || $locked->currentState() === ReviewDecisionSetStateEnum::Expired) {
                $locked->entries()->whereNotNull('payload')->reorder()->update(['payload' => null]);
                $locked->forceFill(['state' => ReviewDecisionSetStateEnum::Stale, 'preparation_position' => null])->save();

                return false;
            }

            return $this->actors->forConsoleCredential($actor->key, fn (): bool => $this->validateChunk($locked, $actor), $binding);
        });
    }

    private function actor(ReviewDecisionSet $set, ApiKey $key): McpReviewActorData
    {
        $unavailable = new ContractException(ContractErrorCodeEnum::Forbidden, 'The key that prepared these decisions is no longer active.');
        $perimeter = $this->scopes->fromApiKey($key);
        $actor = $this->access->actor($key, $perimeter, ApiKeyScopeEnum::BrainReviewWrite);
        if ($actor->person->id !== $set->user_id || $perimeter->scopeType !== $set->scope_type || $perimeter->scopeId !== $set->scope_id) {
            throw $unavailable;
        }

        return $actor;
    }

    private function validateChunk(ReviewDecisionSet $set, McpReviewActorData $actor): bool
    {
        $pending = $set->entries()->whereNotNull('gap_report_id')->where('position', '>', $set->preparation_position ?? -1)
            ->limit(self::CHUNK_SIZE + 1)->get();
        $entries = $pending->take(self::CHUNK_SIZE);
        $gapIds = array_values(array_filter($entries->map(static fn ($entry): ?string => $entry->gap_report_id)->all(), is_string(...)));
        $gaps = $this->gaps->visibleReports($actor, $gapIds)->keyBy('id');
        $refused = $set->preparation_refusals ?? [];
        $entriesCount = $set->entries_count;

        foreach ($entries as $entry) {
            $gapId = (string) $entry->gap_report_id;
            try {
                $gap = $gaps->get($gapId) ?? throw $this->gaps->notOpen([$gapId]);
                if (! hash_equals($entry->digest, ReviewDecisionSetService::gapDigest($gap))) {
                    throw new ContractException(ContractErrorCodeEnum::StaleBase, 'This gap changed during preparation. Read it again.');
                }

                $this->decisions->assertUsable($actor, $gap, $entry->decision, $entry->payload);
            } catch (ContractException $exception) {
                $refused[] = GapReviewDecisionService::refusal($gapId, $exception);
                $entry->delete();
                $entriesCount--;
            }
        }

        $hasMore = $pending->count() > self::CHUNK_SIZE;
        $state = match (true) {
            $hasMore => ReviewDecisionSetStateEnum::Preparing,
            $entriesCount === 0 => ReviewDecisionSetStateEnum::Stale,
            default => ReviewDecisionSetStateEnum::Waiting,
        };
        $set->forceFill([
            'state' => $state,
            'entries_count' => $entriesCount,
            'preparation_refusals' => $refused === [] ? null : $refused,
            'preparation_position' => $hasMore ? $entries->last()?->position : null,
            'expires_at' => $state === ReviewDecisionSetStateEnum::Waiting ? now()->addMinutes(ReviewDecisionSet::LIFETIME_MINUTES) : $set->expires_at,
        ])->save();

        if ($state === ReviewDecisionSetStateEnum::Waiting) {
            $this->notify->execute($set, $actor->person);
        }

        return $hasMore;
    }
}
