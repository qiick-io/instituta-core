<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Data\McpReviewActorData;
use App\Data\ReviewDecisionData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ReviewDecisionEnum;
use App\Exceptions\ContractException;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Mcp\McpGapReviewService;
use App\Services\Mcp\McpReviewAccessService;

/**
 * Validates gap decisions against the live key and its owner. The same check runs before storage
 * and again if the owner confirms the entry.
 *
 * @phpstan-import-type GapDetails from ReviewDecisionData
 */
final readonly class GapReviewDecisionService
{
    public const int MAX_ANSWER_CHARACTERS = 2000;

    public const array ARCHIVE_REASONS = ['obsolete', 'duplicate', 'noise'];

    /** A reason applied to the whole selection needs no original gap from outside the set. */
    public const array BROWSER_ARCHIVE_REASONS = ['obsolete', 'noise'];

    public function __construct(
        private McpGapReviewService $gaps,
        private BrainPerimeterQueryService $perimeters,
        private McpReviewAccessService $access,
        private ProposalContentScreeningService $screening,
        private GapPullRequestService $pullRequests,
        private GapReplyAudienceService $replies,
    ) {}

    /** @param array<string, mixed>|null $details */
    public function assertUsable(?McpReviewActorData $actor, GapReport $gap, ReviewDecisionEnum $decision, ?array $details): void
    {
        $this->assertInput($decision, $details);
        $details ??= [];

        if ($decision === ReviewDecisionEnum::Archive) {
            if (! in_array($details['reason'], $actor === null ? self::BROWSER_ARCHIVE_REASONS : self::ARCHIVE_REASONS, true)) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Archive with a reason of obsolete, duplicate or noise.');
            }
            if ($actor !== null && $details['reason'] === 'duplicate') {
                $duplicateOf = strtolower((string) $details['duplicate_of']);
                $target = $duplicateOf === $gap->id ? null : $this->gaps->visible($actor, [$duplicateOf])->first();
                if ($target === null || isset($target->resolution['duplicate_of'])) {
                    throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Choose the original gap as duplicate_of.');
                }
            }

            return;
        }

        if ($actor === null) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Select an archive reason for the gap reports.');
        }

        if ($decision === ReviewDecisionEnum::AnswerOnly) {
            $answer = (string) $details['answer'];
            $this->screening->assertSafe([$answer]);
            $this->screening->assertNoInlineCredentials([$answer]);
            /** @var GapDetails $details */
            $this->replies->assertUsable($actor, $gap, $details['citations'] ?? []);
        }

        if ($decision === ReviewDecisionEnum::LinkedPr) {
            $source = $this->sourceFor($actor, $gap, strtolower((string) $details['source_id']));
            if ($source === null || $this->pullRequests->match($source, (string) $details['pr_url']) === null) {
                throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Use a pull request URL from a readable GitHub source connected to this gap.');
            }
        }
    }

    /**
     * Check the decision's own fields before keeping its payload for validation.
     *
     * @param  array<string, mixed>|null  $details
     */
    public function assertInput(ReviewDecisionEnum $decision, ?array $details): void
    {
        $fields = match ($decision) {
            ReviewDecisionEnum::Archive => ($details['reason'] ?? null) === 'duplicate' ? ['reason', 'duplicate_of'] : ['reason'],
            ReviewDecisionEnum::AnswerOnly => isset($details['citations']) ? ['answer', 'citations'] : ['answer'],
            ReviewDecisionEnum::LinkedPr => ['source_id', 'pr_url'],
            default => [],
        };
        $details ??= [];
        if (count($fields) !== count($details) || array_diff($fields, array_keys($details)) !== []) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Supply the fields required by the gap decision.');
        }
    }

    /** @return array{proposal_id: null, gap_id: string, reason: string, message: string} */
    public static function refusal(string $gapId, ContractException $exception): array
    {
        return ['proposal_id' => null, 'gap_id' => $gapId, 'reason' => $exception->errorCode->value, 'message' => $exception->getMessage()];
    }

    /** A related item names its source. Without a related item the source must belong to the gap's own scope. */
    private function sourceFor(McpReviewActorData $actor, GapReport $gap, string $sourceId): ?Source
    {
        $readable = fn (PerimeterData $perimeter) => $this->perimeters
            ->restrict(Source::query()->useWritePdo()->whereKey($sourceId), $perimeter)
            ->whereIn('default_visibility', [...array_column($perimeter->maxVisibility->widerLevels(), 'value'), $perimeter->maxVisibility->value]);
        $source = $readable($actor->keyPerimeter)->first();
        if ($source === null || ! $this->access->asPerson($actor, static fn (PerimeterData $perimeter): bool => $readable($perimeter)->exists())) {
            return null;
        }

        $related = array_column($gap->related ?? [], 'item');
        $matches = $related === []
            ? $source->company_id === $gap->company_id && $source->product_id === $gap->product_id
            : Item::query()->useWritePdo()->whereKey($related)->where('source_id', $sourceId)->exists();

        return $matches ? $source : null;
    }
}
