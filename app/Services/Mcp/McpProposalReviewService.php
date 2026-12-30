<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Data\AgentLessonQueueFiltersData;
use App\Data\McpReviewActorData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalRiskEnum;
use App\Enums\ReviewBlockEnum;
use App\Exceptions\ContractException;
use App\Models\Proposal;
use App\Services\AgentLessonDecisionService;
use App\Services\AgentLessonQueueService;
use App\Services\AgentLessonReviewCaseService;
use App\Services\AgentLessonService;
use App\Services\ProposalSummaryService;
use App\Services\ReviewEligibilityService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;

/**
 * Reads open proposals for an owner's agent (#784): counts and groups first, details on demand.
 * The credential and its creator must both see a proposal, and the creator's access says whether
 * they may decide it. Agent lessons have a list of their own, with the drafts of every product in the scope.
 *
 * @phpstan-import-type Summary from ProposalSummaryService
 * @phpstan-import-type LessonDraft from AgentLessonDecisionService
 * @phpstan-import-type ReviewCase from AgentLessonReviewCaseService
 * @phpstan-import-type ScoredCase from AgentLessonReviewCaseService
 *
 * @phpstan-type DiffFile array{path: string, is_comparable: bool, lines: list<array{type: 'same'|'added'|'removed', text: string}>}
 * @phpstan-type Reviewed array{entry: Proposal, summary: Summary, files: list<DiffFile>, block: ReviewBlockEnum|null}
 * @phpstan-type ReviewedLesson array{entry: Proposal, draft: LessonDraft, block: ReviewBlockEnum|null}
 */
final readonly class McpProposalReviewService
{
    public const int DEFAULT_PAGE = 25;

    public const int MAX_PAGE = 50;

    public const int MAX_DETAILS = 20;

    /** Risk is computed on read, so a risk filter looks at this many proposals per call. */
    private const int MAX_SCANNED = 100;

    private const int MAX_COUNTED = 500;

    private const int MAX_DIFF_LINES = 400;

    private const int DIFF_CONTEXT_LINES = 3;

    private const int MAX_DIFF_LINE_CHARACTERS = 2000;

    public function __construct(
        private McpReviewAccessService $access,
        private McpGapReviewService $gaps,
        private ProposalSummaryService $summaries,
        private ReviewEligibilityService $eligibility,
        private AgentLessonDecisionService $lessons,
        private AgentLessonQueueService $lessonQueue,
    ) {}

    /**
     * @return array{proposals: int, lessons: int, gaps: int, is_partial: bool}
     */
    public function counts(McpReviewActorData $actor): array
    {
        $count = fn (bool $isLesson): int => count($this->visibleEntries($actor, self::MAX_COUNTED + 1, $isLesson));
        $proposals = $count(false);
        $lessons = $count(true);
        $gaps = $this->gaps->countOpen($actor);

        return [
            'proposals' => min($proposals, self::MAX_COUNTED),
            'lessons' => min($lessons, self::MAX_COUNTED),
            'gaps' => min($gaps, self::MAX_COUNTED),
            'is_partial' => max($proposals, $lessons, $gaps) > self::MAX_COUNTED,
        ];
    }

    /**
     * Open proposals, oldest first, grouped by risk, action and source.
     *
     * @return array{groups: list<array<string, mixed>>, next_cursor: string|null}
     */
    public function list(McpReviewActorData $actor, ?ProposalRiskEnum $risk, ?string $sourceId, ?string $cursor, int $limit): array
    {
        $scan = $risk === null ? $limit : self::MAX_SCANNED;
        // One more than this call describes, so the end of the list depends only on entries the caller may read.
        $ids = $this->visibleEntries($actor, $scan + 1, sourceId: $sourceId, after: $cursor === null ? null : $this->position($actor, [$risk?->value, $sourceId], $cursor));
        $found = [];
        $last = null;

        foreach (array_chunk(array_slice($ids, 0, $scan), self::DEFAULT_PAGE) as $chunk) {
            $reviewed = $this->review($actor, $this->load($chunk));
            foreach ($chunk as $last) {
                $candidate = $reviewed[$last] ?? null;
                if ($candidate !== null && ($risk === null || $candidate['summary']['risk'] === $risk->value)) {
                    $found[] = $candidate;
                }
                if (count($found) === $limit) {
                    break 2;
                }
            }
        }

        $hasMore = $last !== null && $last !== $ids[count($ids) - 1];

        return ['groups' => $this->groups($found), 'next_cursor' => $hasMore ? $this->cursor($actor, [$risk?->value, $sourceId], $last) : null];
    }

    /**
     * The useful drafts first. The snapshot keeps their order while access and eligibility change.
     *
     * @return array{lessons: list<array<string, mixed>>, undecidable: list<array<string, string>>, next_cursor: string|null}
     */
    public function listLessons(McpReviewActorData $actor, AgentLessonQueueFiltersData $filters, ?string $cursor, int $limit): array
    {
        $undecidable = [];
        $queue = $this->lessonQueue->page('mcp:'.$actor->key->id, $filters, $cursor, max(1, $limit), function () use ($actor, &$undecidable): array {
            $entries = [];
            // The input to scoring is both readers' live view, never just the raw proposal table.
            $this->openEntryQueries($actor, isLesson: true)[0]->select('id')->chunkById(self::MAX_PAGE, function ($chunk) use ($actor, &$entries, &$undecidable): void {
                $ids = $this->access->visibleEntryIds($actor, array_values($chunk->pluck('id')->all()));
                $read = $this->lessons($actor, $ids);
                $entries += $read;
                if (count($undecidable) < self::MAX_PAGE) {
                    $undecidable = array_slice([...$undecidable, ...$this->undecidable($actor, array_values(array_diff($ids, array_keys($read))))], 0, self::MAX_PAGE);
                }
            });

            return $entries;
        }, fn (array $ids): array => $this->lessons($actor, $ids));

        $lessons = [];
        foreach ($queue['entries'] as $id => $entry) {
            $details = $this->casePage($actor, $id, $entry['draft']['cases'], $this->reviewVersion($entry), null);
            $lessons[] = [...$this->lesson($entry), ...$queue['ranks'][$id], 'case_previews' => $details['items'], 'case_cursor' => $details['next_cursor']];
        }

        return ['lessons' => $lessons, 'undecidable' => $undecidable, 'next_cursor' => $queue['next_cursor']];
    }

    /** @return array<string, mixed> */
    public function caseDetails(McpReviewActorData $actor, string $proposalId, ?string $cursor): array
    {
        $reviewed = $this->lessons($actor, [$proposalId])[$proposalId]
            ?? throw new ContractException(ContractErrorCodeEnum::NotFound, 'The lesson is not open in your review perimeter.');
        $cases = $reviewed['draft']['cases'];
        $version = $this->reviewVersion($reviewed);

        return $this->casePage($actor, $proposalId, $cases, $version, $cursor);
    }

    /**
     * @param  list<ScoredCase>  $cases
     * @return array{proposal_id: string, review_version: string, items: list<ReviewCase>, next_cursor: string|null, trust: string}
     */
    private function casePage(McpReviewActorData $actor, string $id, array $cases, string $version, ?string $cursor): array
    {
        $offset = $cursor === null ? 0 : (int) $this->position($actor, [$id, $version], $cursor);
        $next = $offset + AgentLessonQueueService::PREVIEW_CASES;

        return [
            'proposal_id' => $id,
            'review_version' => $version,
            'items' => AgentLessonReviewCaseService::forPreview(array_slice($cases, $offset, AgentLessonQueueService::PREVIEW_CASES)),
            'next_cursor' => $next < count($cases) ? $this->cursor($actor, [$id, $version], (string) $next) : null,
            'trust' => TrustLevelEnum::Untrusted->value,
        ];
    }

    /** @param ReviewedLesson $reviewed */
    public function reviewVersion(array $reviewed): string
    {
        // A preview token covers exactly the information both readers can see.
        $draft = $reviewed['draft'];

        return hash_hmac('sha256', json_encode([
            $reviewed['entry']->id, $draft['text'], AgentLessonReviewCaseService::forPreview($draft['cases']), $reviewed['block']->value ?? 'eligible',
        ], JSON_THROW_ON_ERROR), config()->string('app.key'));
    }

    /**
     * @param  list<string>  $proposalIds  Already checked for both readers.
     * @return list<array<string, string>>
     */
    private function undecidable(McpReviewActorData $actor, array $proposalIds): array
    {
        if ($proposalIds === []) {
            return [];
        }

        $entries = Proposal::query()->useWritePdo()->whereKey($proposalIds)->open()->orderBy('id')->get()->toBase();
        $reasons = $this->lessons->undecidableReasons($entries);
        $labels = $this->lessons->labels($actor->keyPerimeter, $proposalIds);

        return array_values($entries->map(static fn (Proposal $entry): array => [
            'proposal_id' => $entry->id,
            'product_id' => (string) $entry->product_id,
            'product_name' => $labels[$entry->id]['product_name'],
            'reason' => $reasons[$entry->id]->value,
            'review_url' => route('review.proposals.show', $entry),
        ])->all());
    }

    /**
     * The open lesson drafts among these proposals that both the key and its creator can see in full.
     *
     * @param  list<string>  $proposalIds
     * @return array<string, ReviewedLesson>
     */
    public function lessons(McpReviewActorData $actor, array $proposalIds): array
    {
        $ids = $proposalIds === [] ? [] : $this->openEntryQueries($actor, isLesson: true)[0]->whereKey($proposalIds)->orderBy('id')->pluck('id')->all();
        if ($ids === []) {
            return [];
        }

        $entries = Proposal::query()->useWritePdo()->whereKey($this->access->visibleEntryIds($actor, array_values($ids)))
            ->with(['source', 'apiKey.creator', 'proposedByPrincipal'])->orderBy('id')->get()->toBase();
        $drafts = $this->lessons->drafts($actor->keyPerimeter, $entries);
        [$personDrafts, $blocks] = $this->access->asPerson($actor, function (PerimeterData $perimeter) use ($actor, $entries): array {
            $drafts = $this->lessons->drafts($perimeter, $entries);

            return [$drafts, $this->lessons->blocks($perimeter, $actor->person, $entries, $drafts)];
        });

        $lessons = [];
        foreach ($entries as $entry) {
            if (isset($drafts[$entry->id], $personDrafts[$entry->id])) {
                $draft = $drafts[$entry->id];
                $personCases = array_column($personDrafts[$entry->id]['cases'], null, 'task_item_id');
                $draft['cases'] = array_values(array_filter($draft['cases'], static fn (array $case): bool => isset($personCases[$case['task_item_id']])));
                $lessons[$entry->id] = ['entry' => $entry, 'draft' => $draft, 'block' => $blocks[$entry->id] ?? null];
            }
        }

        return $lessons;
    }

    /**
     * @param  ReviewedLesson  $reviewed
     * @return array<string, mixed>
     */
    private function lesson(array $reviewed): array
    {
        ['entry' => $entry, 'draft' => $draft, 'block' => $block] = $reviewed;

        return [
            'proposal_id' => $entry->id,
            'product_id' => $draft['lesson']->product_id,
            ...array_diff_key($draft['text'], ['scope' => true, 'evidence' => true]),
            'evidence' => $draft['text']['evidence'],
            'signal' => $draft['lesson']->draft_signal?->value,
            'review_version' => $this->reviewVersion($reviewed),
            'can_approve' => $block === null,
            'blocked_reason' => $block?->value,
            'review_url' => route('review.proposals.show', $entry),
            'trust' => TrustLevelEnum::Untrusted->value,
        ];
    }

    /**
     * Open entries both readers may see completely, in ID order. A hidden one is skipped without a trace.
     *
     * @return list<string>
     */
    private function visibleEntries(McpReviewActorData $actor, int $limit, bool $isLesson = false, ?string $sourceId = null, ?string $after = null): array
    {
        $visible = [];
        do {
            $ids = [];
            foreach ($this->openEntryQueries($actor, $isLesson) as $entries) {
                $ids = [...$ids, ...$entries
                    ->when($sourceId !== null, static fn (Builder $query) => $query->where('source_id', $sourceId))
                    ->when($after !== null, fn (Builder $query) => $this->after($query, (string) $after))
                    ->orderBy('id')->limit($limit)->pluck('id')->all()];
            }
            $ids = array_values(array_unique($ids));
            sort($ids, SORT_STRING);
            $ids = array_slice($ids, 0, $limit);
            $visible = [...$visible, ...$this->access->visibleEntryIds($actor, $ids)];
            $after = $ids === [] ? null : $ids[count($ids) - 1];
        } while (count($ids) === $limit && count($visible) < $limit);

        return array_slice($visible, 0, $limit);
    }

    /**
     * An opaque position that only this credential can continue, with the same filters.
     *
     * @param  array{string|null, string|null}  $filters
     */
    private function cursor(McpReviewActorData $actor, array $filters, string $last): string
    {
        return Crypt::encryptString(json_encode([$actor->key->id, ...$filters, $last], JSON_THROW_ON_ERROR));
    }

    /** @param array{string|null, string|null} $filters */
    private function position(McpReviewActorData $actor, array $filters, string $cursor): string
    {
        try {
            $position = json_decode(Crypt::decryptString($cursor), true);
        } catch (DecryptException) {
            $position = null;
        }

        return is_array($position) && array_slice($position, 0, 3) === [$actor->key->id, ...$filters] && is_string($position[3] ?? null)
            ? $position[3]
            : throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'The cursor is not valid for this key and these filters. Start the list again.');
    }

    /**
     * @param  non-empty-list<string>  $proposalIds
     * @return array{proposals: list<array<string, mixed>>, diff?: array{lines: list<array{type: string, text: string}>, truncated: bool}}
     */
    public function detail(McpReviewActorData $actor, array $proposalIds, bool $shouldIncludeDiff): array
    {
        $reviewed = $this->reviewOpen($actor, $proposalIds);

        return [
            'proposals' => array_map($this->entry(...), $reviewed),
            // Changed text is for a person who may review it.
            ...($shouldIncludeDiff ? ['diff' => $reviewed[0]['block'] === ReviewBlockEnum::Permission
                ? ['lines' => [], 'truncated' => true] : $this->diff($reviewed[0]['files'])] : []),
        ];
    }

    /**
     * Every requested entry in the requested order, or one refusal that does not say which is
     * missing, decided or hidden.
     *
     * @param  list<string>  $proposalIds
     * @return list<Reviewed>
     *
     * @throws ContractException
     */
    public function reviewOpen(McpReviewActorData $actor, array $proposalIds): array
    {
        $ids = array_map(strtolower(...), $proposalIds);
        $reviewed = $this->review($actor, $this->load($this->access->visibleEntryIds($actor, $ids)));
        if (count($reviewed) !== count($ids)) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'A proposal is not open for review in your perimeter. List them with instituta_reviews, and lesson drafts with type lesson. A lesson whose task records you or the person cannot read is decided on its own page.');
        }

        return array_map(static fn (string $id): array => $reviewed[$id], $ids);
    }

    /**
     * What both readers see, with the creator's right to decide.
     *
     * @param  Collection<int, Proposal>  $entries
     * @return array<string, Reviewed>
     */
    private function review(McpReviewActorData $actor, Collection $entries): array
    {
        if ($entries->isEmpty()) {
            return [];
        }

        $blocks = $this->access->asPerson($actor, fn (PerimeterData $perimeter): array => $this->eligibility->blocks($perimeter, $actor->person, $entries));
        $described = $this->summaries->withLines($actor->keyPerimeter, $entries);

        $reviewed = [];
        foreach ($entries as $entry) {
            if (isset($described[$entry->id])) {
                $reviewed[$entry->id] = ['entry' => $entry, ...$described[$entry->id], 'block' => ProposalSummaryService::blockIncomplete($blocks[$entry->id], $described[$entry->id]['files'])];
            }
        }

        return $reviewed;
    }

    /**
     * @param  list<string>  $ids  Already checked for both readers.
     * @return Collection<int, Proposal>
     */
    private function load(array $ids): Collection
    {
        return Proposal::query()->useWritePdo()->whereKey($ids)->open()->reviewEntries()
            ->with(['source', 'apiKey.creator', 'proposedByPrincipal'])->orderBy('id')->get()->toBase()
            ->reject(static fn (Proposal $entry): bool => AgentLessonService::isReservedPath($entry->path))->values();
    }

    /**
     * Separate queries, because one with an OR over both scopes reads every open proposal on MySQL.
     *
     * @return non-empty-list<Builder<Proposal>>
     */
    private function openEntryQueries(McpReviewActorData $actor, bool $isLesson = false): array
    {
        $listed = Proposal::query()->open()->reviewEntries()
            ->whereLike('path', AgentLessonService::PATH_PREFIX.'%', not: ! $isLesson);
        if ($isLesson && $actor->keyPerimeter->scopeType !== ScopeTypeEnum::Product) {
            return [$listed->lessonsBelow($actor->keyPerimeter)];
        }

        $queries = [(clone $listed)->visibleIn($actor->keyPerimeter)];
        if (! $isLesson && $actor->keyPerimeter->scopeType !== ScopeTypeEnum::Product) {
            $queries[] = $listed->belowForReview($actor->keyPerimeter, isLesson: false);
        }

        return $queries;
    }

    /**
     * A plain range on the key makes MySQL sort the whole scope and prove access to every row first.
     * Behind an expression it keeps reading in key order and stops at the limit.
     *
     * @param  Builder<Proposal>  $entries
     * @return Builder<Proposal>
     */
    private function after(Builder $entries, string $cursor): Builder
    {
        return in_array($entries->getModel()->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
            ? $entries->whereRaw("CONCAT(id, '') > ?", [$cursor])
            : $entries->where('id', '>', $cursor);
    }

    /**
     * @param  list<Reviewed>  $reviewed
     * @return list<array<string, mixed>>
     */
    private function groups(array $reviewed): array
    {
        $groups = [];
        foreach ($reviewed as ['entry' => $entry, 'summary' => $summary, 'block' => $block]) {
            $order = array_search($summary['risk'], array_column(ProposalRiskEnum::cases(), 'value'), true);
            $key = $order.'|'.$summary['action'].'|'.$entry->source_id;
            $groups[$key] ??= [
                'risk' => $summary['risk'], 'action' => $summary['action'], 'source_id' => $entry->source_id, 'effect' => $summary['effect'], 'count' => 0, 'proposals' => [],
            ];
            $groups[$key]['count']++;
            $groups[$key]['proposals'][] = [
                'proposal_id' => $entry->id,
                'summary' => $summary['sentence'],
                'documents' => max(1, count($summary['documents'])),
                ...$this->decidable($summary, $block),
                'trust' => TrustLevelEnum::Untrusted->value,
            ];
        }
        ksort($groups);

        return array_values($groups);
    }

    /**
     * @param  Reviewed  $reviewed
     * @return array<string, mixed>
     */
    public function entry(array $reviewed): array
    {
        ['entry' => $entry, 'summary' => $summary, 'block' => $block] = $reviewed;
        if ($block === ReviewBlockEnum::Permission) {
            $summary = ProposalSummaryService::withoutChangedText($summary);
        }

        return [
            'proposal_id' => $entry->id,
            'summary' => $summary['sentence'],
            ...array_diff_key($summary, ['sentence' => true]),
            ...$this->decidable($summary, $block),
            'review_url' => route('review.proposals.show', $entry),
            'trust' => TrustLevelEnum::Untrusted->value,
        ];
    }

    /**
     * @param  Summary  $summary
     * @return array{can_decide: bool, blocked_reason: string|null, batchable: bool}
     */
    private function decidable(array $summary, ?ReviewBlockEnum $block): array
    {
        return ['can_decide' => $block === null, 'blocked_reason' => $block?->value, 'batchable' => $summary['risk'] !== ProposalRiskEnum::High->value];
    }

    /**
     * Changed lines with a little context. Long unchanged runs become one line, so a change far down is not cut off.
     *
     * @param  list<DiffFile>  $files
     * @return array{lines: list<array{type: string, text: string}>, truncated: bool}
     */
    private function diff(array $files): array
    {
        $shown = [];
        $isTruncated = false;

        foreach ($files as $file) {
            $isTruncated = $isTruncated || ! $file['is_comparable'];
            if (count($files) > 1) {
                $shown[] = ['type' => 'file', 'text' => $file['path']];
            }

            $near = [];
            foreach ($file['lines'] as $position => $line) {
                if ($line['type'] !== 'same') {
                    foreach (range($position - self::DIFF_CONTEXT_LINES, $position + self::DIFF_CONTEXT_LINES) as $neighbour) {
                        $near[$neighbour] = true;
                    }
                }
            }

            $skipped = 0;
            foreach ([...$file['lines'], null] as $position => $line) {
                if ($line !== null && ! isset($near[$position])) {
                    $skipped++;

                    continue;
                }
                if ($skipped > 0) {
                    $shown[] = ['type' => 'skipped', 'text' => (string) $skipped];
                    $skipped = 0;
                }
                if ($line !== null) {
                    $isTruncated = $isTruncated || mb_strlen($line['text']) > self::MAX_DIFF_LINE_CHARACTERS;
                    $shown[] = [...$line, 'text' => mb_substr($line['text'], 0, self::MAX_DIFF_LINE_CHARACTERS)];
                }
            }
        }

        return ['lines' => array_slice($shown, 0, self::MAX_DIFF_LINES), 'truncated' => $isTruncated || count($shown) > self::MAX_DIFF_LINES];
    }
}
