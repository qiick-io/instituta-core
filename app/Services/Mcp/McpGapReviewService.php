<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\TrustLevelEnum;
use App\Data\McpReviewActorData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\GapTriageOutcomeEnum;
use App\Enums\ProposalStatusEnum;
use App\Exceptions\ContractException;
use App\Models\GapReport;
use App\Models\GapTriage;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Proposal;
use App\Models\Source;
use App\Services\AgentLessonService;
use App\Services\GapDraftPolicyService;
use App\Services\GapGroupingService;
use App\Services\GapReportQueryService;
use App\Services\HybridSearchService;
use App\Services\IndexedContractService;
use Illuminate\Support\Collection;

/** Reads grouped gaps and answer candidates for the MCP tool (#753). Every stored text is untrusted. */
final readonly class McpGapReviewService
{
    public const int DEFAULT_GROUPS = 10;

    public const int MAX_GROUPS = 25;

    private const int MAX_REPORTS = 500;

    public const int MAX_GROUPED_REPORTS = 5000;

    private const int MAX_CANDIDATES = 5;

    /** Hits the creator cannot read or an agent cannot cite are dropped after the search. */
    private const int SEARCHED_CANDIDATES = 20;

    private const int MAX_QUERY_CHARACTERS = 500;

    public function __construct(
        private McpReviewAccessService $access,
        private GapReportQueryService $gapReports,
        private GapGroupingService $grouping,
        private IndexedContractService $contract,
        private int $maxGroupedReports = self::MAX_GROUPED_REPORTS,
    ) {}

    /**
     * @param  array{reports: non-empty-list<GapReport>, duplicate_ids: list<string>}  $group
     * @return array{int, string}
     */
    private static function position(array $group): array
    {
        return [-count($group['reports']), $group['reports'][0]->id];
    }

    /** @return array{groups: list<array<string, mixed>>, next_cursor: string|null, has_older_reports: bool} */
    public function list(McpReviewActorData $actor, ?GapReportKindEnum $kind, ?string $productId, ?string $cursor, int $limit): array
    {
        $productId = $this->contract->productIdForSelector($actor->keyPerimeter, $productId);
        if ($cursor !== null && str_starts_with($cursor, '0.')) {
            $before = $this->visibleReports($actor, [substr($cursor, 2)], isOpenOnly: false)->first()
                ?? throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'This gap listing cursor is no longer available. Restart the listing.');
            $reports = $this->newestVisible($actor, $kind, $productId, $limit, $before);

            return $this->describeWindow($actor, $reports, $limit);
        }

        // shortcut: group one bounded window per page when the backlog is too large to group globally.
        $reports = $this->newestVisible($actor, $kind, $productId, max($this->maxGroupedReports, $limit));
        if ($reports->count() > $this->maxGroupedReports) {
            if ($cursor !== null) {
                throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The backlog has grown since this cursor was issued. Restart the listing.');
            }

            return $this->describeWindow($actor, $reports, $limit);
        }
        $groups = $this->grouping->group($reports);

        // Most reported first. The key of a group is stable while its reports are, so a cursor
        // can resume after the group it names even when others changed.
        usort($groups, static fn (array $left, array $right): int => self::position($left) <=> self::position($right));
        if ($cursor !== null) {
            [$count, $leadId] = explode('.', $cursor);
            $groups = array_values(array_filter($groups, static fn (array $group): bool => self::position($group) > [-(int) $count, $leadId]));
        }

        $page = array_slice($groups, 0, $limit);
        $last = $page === [] ? null : $page[count($page) - 1];

        return [
            'groups' => $this->describe($actor, $page),
            'next_cursor' => $last !== null && count($groups) > $limit ? count($last['reports']).'.'.$last['reports'][0]->id : null,
            'has_older_reports' => false,
        ];
    }

    /**
     * @param  Collection<int, GapReport>  $reports  Newest first.
     * @return array{groups: list<array<string, mixed>>, next_cursor: string|null, has_older_reports: bool}
     */
    private function describeWindow(McpReviewActorData $actor, Collection $reports, int $limit): array
    {
        $window = $reports->take($limit);
        $tail = $window->last();

        return [
            'groups' => $this->describe($actor, $this->grouping->group($window)),
            'next_cursor' => $tail !== null && $reports->count() > $limit ? '0.'.$tail->id : null,
            'has_older_reports' => false,
        ];
    }

    /** Open reports both may see, counted up to one more than the grouping limit. */
    public function countOpen(McpReviewActorData $actor): int
    {
        return $this->newestVisible($actor, null, null)->count();
    }

    /**
     * Read bounded SQL pages under both perimeters. Listing groups all matches before ordering
     * them. The review badge stops at one more than its count limit.
     *
     * @return Collection<int, GapReport>
     */
    private function newestVisible(McpReviewActorData $actor, ?GapReportKindEnum $kind, ?string $productId, int $maximum = self::MAX_REPORTS, ?GapReport $before = null): Collection
    {
        $visible = new Collection;
        $last = $before;
        $pageSize = min($maximum, self::MAX_REPORTS);

        do {
            $page = $this->gapReports->newestOpen($actor->keyPerimeter, $pageSize + 1, $kind, $productId, $last);
            $last = $page->last();
            foreach ($this->visibleToPerson($actor, $page) as $gap) {
                $visible->push($gap);
            }
        } while ($page->count() > $pageSize && $visible->count() <= $maximum);

        return $visible->take($maximum + 1);
    }

    /**
     * @param  non-empty-list<string>  $gapIds
     * @return array{groups: list<array<string, mixed>>, next_cursor: null, has_older_reports: false, gaps: list<array<string, mixed>>, answer_candidates: list<array<string, mixed>>}
     */
    public function detail(McpReviewActorData $actor, array $gapIds): array
    {
        $gapReports = $this->visible($actor, $gapIds, isOpenRequired: true);

        $groups = $this->grouping->group($gapReports);

        return [
            'groups' => $this->describe($actor, $groups),
            'next_cursor' => null,
            'has_older_reports' => false,
            'gaps' => array_values($gapReports->sortBy([['created_at', 'asc'], ['id', 'asc']])->map(static fn (GapReport $gapReport): array => [
                'id' => $gapReport->id,
                'kind' => $gapReport->kind->value,
                'summary' => $gapReport->summary,
                'question' => $gapReport->question,
                'related' => array_map(static fn (array $related): array => [
                    'item_id' => $related['item'],
                    'anchor' => $related['anchor'],
                    'path' => $related['path'],
                    'title' => $related['title'],
                ], $gapReport->related ?? []),
                'reported_at' => $gapReport->created_at?->toIso8601String(),
                'trust' => TrustLevelEnum::Untrusted->value,
            ])->all()),
            'answer_candidates' => $this->candidates($actor, $groups),
        ];
    }

    /**
     * Every requested gap, or one refusal that names the missing, hidden and, with $isOpenRequired, closed IDs without saying which case applies.
     *
     * @param  non-empty-list<string>  $gapIds
     * @return Collection<int, GapReport>
     *
     * @throws ContractException
     */
    public function visible(McpReviewActorData $actor, array $gapIds, bool $isOpenRequired = false): Collection
    {
        $gapReports = $this->visibleReports($actor, $gapIds, $isOpenRequired);
        $usable = $gapReports->pluck('id')->all();
        $refused = array_values(array_diff($gapIds, $usable));

        return $refused === [] ? $gapReports : throw $this->notOpen($refused);
    }

    /**
     * The gaps among these that both may see.
     *
     * @param  list<string>  $gapIds
     * @return list<string>
     */
    public function visibleIds(McpReviewActorData $actor, array $gapIds, bool $isOpenOnly = true): array
    {
        return array_values($this->visibleReports($actor, $gapIds, $isOpenOnly)->map(static fn (GapReport $gapReport): string => $gapReport->id)->all());
    }

    /**
     * @param  list<string>  $gapIds
     * @return Collection<int, GapReport>
     */
    public function visibleReports(McpReviewActorData $actor, array $gapIds, bool $isOpenOnly = true): Collection
    {
        return $this->visibleToPerson($actor, $this->gapReports->findManyInPerimeter($actor->keyPerimeter, $gapIds))
            ->filter(static fn (GapReport $gapReport): bool => ! $isOpenOnly || $gapReport->status === GapReportStatusEnum::Open);
    }

    /**
     * Names only request UUIDs, with the same refusal for closed, hidden and unknown reports.
     *
     * @param  non-empty-list<string>  $gapIds
     */
    public function notOpen(array $gapIds): ContractException
    {
        $named = count($gapIds) === 1 ? 'Gap '.$gapIds[0].' is' : 'Gaps '.implode(', ', $gapIds).' are';

        return new ContractException(ContractErrorCodeEnum::NotFound, $named.' not open in your perimeter. List them with instituta_gaps.');
    }

    /**
     * @param  Collection<int, GapReport>  $gapReports
     * @return Collection<int, GapReport>
     */
    private function visibleToPerson(McpReviewActorData $actor, Collection $gapReports): Collection
    {
        if ($gapReports->isEmpty()) {
            return $gapReports;
        }

        $forPerson = $this->access->asPerson($actor, fn (PerimeterData $perimeter): Collection => $this->gapReports
            ->findManyInPerimeter($perimeter, array_values($gapReports->map(static fn (GapReport $gapReport): string => $gapReport->id)->all())))->keyBy('id');

        return $gapReports->filter(static function (GapReport $gapReport) use ($forPerson): bool {
            $seen = $forPerson->get($gapReport->id);
            if ($seen === null) {
                return false;
            }

            $seenItems = array_column($seen->related ?? [], 'item');
            $wasAboutItems = ($gapReport->related ?? []) !== [];
            $gapReport->related = array_values(array_filter($gapReport->related ?? [], static fn (array $related): bool => in_array($related['item'], $seenItems, true)));

            // The key and its creator each see a different item: neither may stand in for the other.
            return ! $wasAboutItems || $gapReport->related !== [];
        })->values();
    }

    /**
     * @param  list<array{reports: non-empty-list<GapReport>, duplicate_ids: list<string>}>  $groups
     * @return list<array<string, mixed>>
     */
    private function describe(McpReviewActorData $actor, array $groups): array
    {
        $gapIds = array_merge(...array_map(static fn (array $group): array => array_column($group['reports'], 'id'), $groups));
        $sources = array_filter(array_merge(...array_map(static fn (array $group): array => array_column($group['reports'], 'resolution_source_id'), $groups)));
        $liveSources = $sources === [] ? [] : array_fill_keys(Source::query()->useWritePdo()->where('organisation_id', $actor->key->organisation_id)
            ->whereKey(array_values(array_unique($sources)))->pluck('id')->all(), true);
        $triages = GapTriage::query()->useWritePdo()->whereIn('gap_report_id', $gapIds)->orderByDesc('id')->get()->toBase();
        $proposals = Proposal::query()->useWritePdo()
            ->whereKey($this->access->visibleProposalIds($actor, array_values(array_unique(array_filter($triages->map(static fn (GapTriage $triage): ?string => $triage->proposal_id)->all())))))
            ->get(['id', 'status'])->keyBy('id');

        return array_map(function (array $group) use ($triages, $proposals, $liveSources): array {
            $reports = $group['reports'];
            $ids = array_map(static fn (GapReport $gapReport): string => $gapReport->id, $reports);
            // A draft the caller cannot read, or that no longer exists, leaves no trace in the listing.
            $groupTriages = $triages->filter(static fn (GapTriage $candidate): bool => in_array($candidate->gap_report_id, $ids, true))
                ->filter(static fn (GapTriage $candidate): bool => $candidate->outcome === GapTriageOutcomeEnum::Unanswered || $proposals->has($candidate->proposal_id ?? ''));
            $triage = $groupTriages->first();
            $draft = $groupTriages->first(static fn (GapTriage $candidate): bool => $proposals->get($candidate->proposal_id ?? '')?->status === ProposalStatusEnum::Open);

            return [
                'lead_gap_id' => $reports[0]->id,
                'gap_ids' => $ids,
                'kind' => $reports[0]->kind->value,
                'reports' => count($reports),
                'reporters' => count(array_unique(array_map(static fn (GapReport $gapReport): string => $gapReport->reported_by_principal_id, $reports))),
                'first_reported_at' => $reports[0]->created_at?->toIso8601String(),
                'last_reported_at' => max(array_map(static fn (GapReport $gapReport): string => (string) $gapReport->created_at?->toIso8601String(), $reports)),
                'summary' => $reports[0]->summary,
                'trust' => TrustLevelEnum::Untrusted->value,
                'duplicate_gap_ids' => $group['duplicate_ids'],
                // Matches by meaning are not computed yet.
                'maybe_related_gap_ids' => [],
                'triage' => $triage === null ? null : $this->triage($triage, $proposals->get($triage->proposal_id ?? '')),
                'draft_proposal_id' => $draft?->proposal_id,
                'linked_gap_ids' => array_values(array_map(
                    static fn (GapReport $gap): string => $gap->id,
                    array_filter($reports, static fn (GapReport $gap): bool => isset($liveSources[$gap->resolution_source_id ?? ''])),
                )),
            ];
        }, $groups);
    }

    /** @return array<string, mixed> */
    private function triage(GapTriage $triage, ?Proposal $proposal): array
    {
        return [
            'outcome' => $triage->outcome->value,
            'missing' => $triage->missing,
            'could_answer_principal_id' => $triage->could_answer_principal_id,
            'could_answer_role' => $triage->could_answer_role,
            'proposal_id' => $proposal?->id,
            'proposal_status' => $proposal?->status->value,
            'recorded_at' => $triage->updated_at?->toIso8601String(),
            'trust' => TrustLevelEnum::Untrusted->value,
        ];
    }

    /**
     * Sections that may answer the gaps. Keyword search only: gap text is written by any reporter,
     * so it never leaves the instance for an embedding provider here.
     *
     * @param  list<array{reports: non-empty-list<GapReport>, duplicate_ids: list<string>}>  $groups
     * @return list<array<string, mixed>>
     */
    private function candidates(McpReviewActorData $actor, array $groups): array
    {
        $leads = array_map(static fn (array $group): GapReport => $group['reports'][0], $groups);
        $query = implode(' ', array_map(static fn (GapReport $lead): string => $lead->summary, $leads));
        if (count($leads) === 1) {
            $query .= ' '.$leads[0]->question;
        }

        /** @var list<array{id: string, anchor: string|null, heading: string|null, snippet: string, trust: string, authority: string, citation: array{source: string, path: string}}> $hits */
        $hits = $this->contract->search($actor->keyPerimeter, $actor->key, trim(mb_substr($query, 0, self::MAX_QUERY_CHARACTERS)),
            limit: self::SEARCHED_CANDIDATES, mode: HybridSearchService::MODE_KEYWORD)['results'];
        $visibleItems = $this->access->visibleItemIds($actor, array_values(array_unique(array_column($hits, 'id'))));
        $items = Item::query()->useWritePdo()->whereKey($visibleItems)->with('source')->get()->keyBy('id');
        $isNativeOnly = GapDraftPolicyService::isNativeOnly($actor->key->organisation_id);
        $sections = ItemSection::query()->useWritePdo()->whereIn('item_id', $visibleItems)
            ->whereIn('anchor', array_values(array_filter(array_column($hits, 'anchor'), is_string(...))))
            ->get(['id', 'item_id', 'anchor', 'markdown'])
            ->keyBy(static fn (ItemSection $section): string => $section->item_id.'#'.$section->anchor);

        $candidates = [];
        foreach ($hits as $hit) {
            $item = $items->get($hit['id']);
            $sectionHash = ItemSection::hashOf($sections->get($hit['id'].'#'.$hit['anchor'])?->markdown);
            if ($item === null || $sectionHash === null || AgentLessonService::isReservedPath($hit['citation']['path'])) {
                continue;
            }

            $candidates[] = [
                'item_id' => $hit['id'],
                'anchor' => $hit['anchor'],
                'heading' => $hit['heading'],
                'snippet' => $hit['snippet'],
                'section_hash' => $sectionHash,
                'source_id' => $hit['citation']['source'],
                'trust' => $hit['trust'],
                'authority' => $hit['authority'],
                'can_support_draft' => GapDraftPolicyService::canSupportDraft($item, $isNativeOnly),
                'citation' => $hit['citation'],
            ];
        }

        return array_slice($candidates, 0, self::MAX_CANDIDATES);
    }
}
