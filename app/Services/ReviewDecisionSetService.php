<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Data\McpReviewActorData;
use App\Enums\GapReportStatusEnum;
use App\Enums\ProposalRiskEnum;
use App\Enums\ReviewBlockEnum;
use App\Enums\ReviewDecisionEnum;
use App\Models\ApiKey;
use App\Models\GapReport;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\ReviewDecisionEntry;
use App\Models\ReviewDecisionSet;
use App\Models\User;
use App\Services\Mcp\McpActingCredentialService;
use App\Services\Mcp\McpGapReviewService;
use App\Services\Mcp\McpReviewAccessService;

/**
 * Reads a decision set as the person who must confirm it sees it now (#784): every entry is
 * described again from the live records and compared with what was prepared.
 *
 * @phpstan-import-type Summary from ProposalSummaryService
 *
 * @phpstan-type LiveEntry array{entry: ReviewDecisionEntry, summary: Summary|null, files: list<array{path: string, is_comparable: bool, lines: list<array{type: 'same'|'added'|'removed', text: string}>}>, gap: GapReport|null, block: ReviewBlockEnum|null}
 */
final readonly class ReviewDecisionSetService
{
    private const int GAP_DIGEST_VERSION = 1;

    public function __construct(
        private ProposalSummaryService $summaries,
        private ReviewEligibilityService $eligibility,
        private GapReportQueryService $gapReports,
        private McpActingCredentialService $credentials,
        private CredentialLockService $locks,
        private ProposalTextScanService $scan,
        private SessionPerimeterService $sessions,
        private McpReviewAccessService $access,
        private McpGapReviewService $gaps,
    ) {}

    /** The stored report, not the part of it that one reader sees. */
    public static function gapDigest(GapReport $gapReport): string
    {
        return hash('sha256', serialize([self::GAP_DIGEST_VERSION, ...array_map(
            static fn (string $column): string => (string) $gapReport->getRawOriginal($column), ['id', 'kind', 'summary', 'question', 'related'],
        )]));
    }

    /**
     * Call it as the person. An entry without a block can be confirmed as prepared.
     *
     * @return list<LiveEntry>
     */
    public function live(ReviewDecisionSet $set, PerimeterData $perimeter, User $person): array
    {
        $entries = $set->entries()->get();
        $proposals = Proposal::query()->visibleIn($perimeter, array_values($entries->pluck('proposal_id')->filter()->all()))->open()->reviewEntries()
            ->get()->toBase()->reject(static fn (Proposal $proposal): bool => AgentLessonService::isReservedPath($proposal->path))->values();
        $described = $this->summaries->withLines($perimeter, $proposals);
        $blocks = $this->eligibility->blocks($perimeter, $person, $proposals);
        $gapIds = array_values($entries->pluck('gap_report_id')->filter()->all());
        $gaps = $gapIds === [] || $perimeter->role !== RoleEnum::Owner ? collect()
            : $this->gapReports->findManyInPerimeter($perimeter, $gapIds)->where('status', GapReportStatusEnum::Open)->keyBy('id');

        return array_map(function (ReviewDecisionEntry $entry) use ($set, $described, $blocks, $gaps): array {
            $proposal = $described[$entry->proposal_id ?? ''] ?? null;
            $gap = $gaps->get($entry->gap_report_id ?? '');
            $digest = $proposal['summary']['digest'] ?? ($gap === null ? null : self::gapDigest($gap));
            $block = $proposal === null ? null : ProposalSummaryService::blockIncomplete($blocks[$entry->proposal_id ?? ''] ?? null, $proposal['files']);

            return [
                'entry' => $entry,
                'summary' => $proposal['summary'] ?? null,
                'files' => $proposal['files'] ?? [],
                'gap' => $gap,
                'block' => match (true) {
                    $digest === null || ! hash_equals($entry->digest, $digest) => ReviewBlockEnum::Changed,
                    $block !== null && ! self::isExpiryIrrelevant($block, $entry->decision) => $block,
                    // The person can see a competing change that the key could not.
                    ($proposal['summary']['risk'] ?? null) === ProposalRiskEnum::High->value && $set->entries_count > 1 => ReviewBlockEnum::HighRiskAlone,
                    default => null,
                },
            ];
        }, array_values($entries->all()));
    }

    /** An expired batch can no longer be published, but it can still be rejected. */
    public static function isExpiryIrrelevant(ReviewBlockEnum $block, ReviewDecisionEnum $decision): bool
    {
        return $block === ReviewBlockEnum::Expired && $decision === ReviewDecisionEnum::Reject;
    }

    public function isKeyActive(?ApiKey $key): bool
    {
        if ($key === null || $key->revoked_at !== null || $key->expires_at?->isPast()) {
            return false;
        }

        $chain = $this->locks->ownerChain($key->owner_principal_id);

        return $this->locks->isChainActive($key->owner_principal_id, Principal::query()->useWritePdo()->whereKey($chain)->get()->keyBy('id'));
    }

    /**
     * The confirmation page. Only its person reaches this.
     *
     * @return array<string, mixed>
     */
    public function page(ReviewDecisionSet $set, User $person): array
    {
        $perimeter = $this->credentials->perimeterOf($person, $set->organisation_id, $set->scope_type, $set->scope_id);
        $isWaiting = $set->isWaiting();
        $live = $isWaiting && $perimeter?->role === RoleEnum::Owner ? $this->live($set, $perimeter, $person) : [];
        $key = $set->apiKey()->first();
        $problem = match (true) {
            ! $isWaiting => null,
            $perimeter?->role !== RoleEnum::Owner => 'access_lost',
            ! $this->isKeyActive($key) => 'key_inactive',
            count($live) !== $set->entries_count || in_array(ReviewBlockEnum::Changed, array_column($live, 'block'), true) => 'changed',
            array_filter(array_column($live, 'block')) !== [] => 'blocked',
            default => null,
        };

        return [
            'id' => $set->id,
            'state' => $set->currentState()->value,
            'scope' => $this->sessions->labelForScope($set->scope_type, $set->scope_id),
            'key_name' => $key === null ? null : $this->scan->visible($key->name),
            'expires_at' => $set->expires_at->toIso8601String(),
            'problem' => $problem,
            'entries' => $live !== [] ? array_map($this->liveRow(...), $live) : $this->storedRows($set, $perimeter),
        ];
    }

    /**
     * @param  LiveEntry  $live
     * @return array<string, mixed>
     */
    private function liveRow(array $live): array
    {
        ['entry' => $entry, 'summary' => $summary, 'gap' => $gap] = $live;

        return [
            ...$this->row($entry),
            'block' => $live['block']?->value,
            'summary' => $summary,
            'files' => $live['files'],
            'gap' => $gap === null ? null : [
                'kind' => $gap->kind->value,
                'summary' => $this->scan->visible($gap->summary),
                'question' => $gap->question === null ? null : $this->scan->visible($gap->question),
            ],
            'label' => $summary['path'] ?? null,
        ];
    }

    /**
     * Results of a set that no longer waits. Decided proposals have no text left to compare.
     *
     * @return list<array<string, mixed>>
     */
    private function storedRows(ReviewDecisionSet $set, ?PerimeterData $perimeter): array
    {
        $entries = $set->entries()->get();
        $paths = $perimeter === null ? collect() : Proposal::query()->visibleIn($perimeter, array_values($entries->pluck('proposal_id')->filter()->all()))->pluck('path', 'id');

        return array_values($entries->map(fn (ReviewDecisionEntry $entry): array => [
            ...$this->row($entry), 'block' => null, 'summary' => null, 'files' => [], 'gap' => null,
            'label' => is_string($path = $paths->get($entry->proposal_id ?? '')) ? $this->scan->visible($path) : null,
        ])->all());
    }

    /** @return array<string, mixed> */
    private function row(ReviewDecisionEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'kind' => $entry->gap_report_id === null ? 'proposal' : 'gap',
            'decision' => $entry->decision->value,
            'note' => $entry->note === null ? null : $this->scan->visible($entry->note),
            'result' => $entry->result?->value,
            'reason' => $entry->reason,
        ];
    }

    /**
     * What the agent reads after the person decided: states and codes, never text. An entry that the
     * credential or its creator can no longer read completely is left out.
     *
     * @return array<string, mixed>|null Null when nothing readable is left.
     */
    public function result(ReviewDecisionSet $set, McpReviewActorData $actor): ?array
    {
        $entries = $set->entries()->get();
        $readable = [
            ...$this->access->visibleEntryIds($actor, array_values($entries->pluck('proposal_id')->filter()->all())),
            ...$this->gaps->visibleIds($actor, array_values($entries->pluck('gap_report_id')->filter()->all()), isOpenOnly: false),
        ];
        $entries = $entries->filter(static fn (ReviewDecisionEntry $entry): bool => in_array($entry->proposal_id ?? $entry->gap_report_id, $readable, true));

        return $entries->isEmpty() ? null : [
            'decision_set_id' => $set->id,
            'state' => $set->currentState()->value,
            'confirm_url' => route('review.decisions.show', $set),
            'expires_at' => $set->expires_at->toIso8601String(),
            'confirmed_at' => $set->confirmed_at?->toIso8601String(),
            'entries' => array_values($entries->map(static fn (ReviewDecisionEntry $entry): array => [
                'proposal_id' => $entry->proposal_id,
                'gap_id' => $entry->gap_report_id,
                'decision' => $entry->decision->value,
                'result' => $entry->result?->value,
                'reason' => $entry->reason,
            ])->all()),
        ];
    }
}
