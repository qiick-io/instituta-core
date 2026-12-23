<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\TrustLevelEnum;
use App\Data\McpReviewActorData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalRiskEnum;
use App\Enums\ReviewBlockEnum;
use App\Exceptions\ContractException;
use App\Models\Proposal;
use App\Services\AgentLessonService;
use App\Services\ProposalQueryService;
use App\Services\ProposalSummaryService;
use App\Services\ReviewEligibilityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Reads open proposals for an owner's agent (#784): counts and groups first, details on demand.
 * The credential and its creator must both see a proposal, and the creator's access says whether
 * they may decide it. Agent lessons stay out, because each needs a full review on its own page.
 *
 * @phpstan-import-type Summary from ProposalSummaryService
 *
 * @phpstan-type DiffFile array{path: string, is_comparable: bool, lines: list<array{type: 'same'|'added'|'removed', text: string}>}
 * @phpstan-type Reviewed array{entry: Proposal, summary: Summary, files: list<DiffFile>, block: ReviewBlockEnum|null}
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
        private ProposalQueryService $proposals,
        private ProposalSummaryService $summaries,
        private ReviewEligibilityService $eligibility,
    ) {}

    /**
     * Lessons are only counted: each needs a full review on its own page.
     *
     * @return array{proposals: int, lessons: int, gaps: int, is_partial: bool}
     */
    public function counts(McpReviewActorData $actor): array
    {
        $count = function (bool $isLesson) use ($actor): int {
            $ids = array_values($this->openEntries($actor, $isLesson)->orderByDesc('id')->limit(self::MAX_COUNTED + 1)->pluck('id')->all());

            return count($this->access->visibleProposalIds($actor, $ids));
        };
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
        $found = [];
        $scanned = 0;
        $hasMore = true;

        while ($hasMore && count($found) < $limit && $scanned < self::MAX_SCANNED) {
            $size = $risk === null ? $limit - count($found) : min(self::DEFAULT_PAGE, self::MAX_SCANNED - $scanned);
            $ids = array_values($this->openEntries($actor)
                ->when($sourceId !== null, static fn (Builder $entries) => $entries->where('source_id', $sourceId))
                ->when($cursor !== null, fn (Builder $entries) => $this->after($entries, (string) $cursor))
                ->orderBy('id')->limit($size + 1)->pluck('id')->all());
            $hasMore = count($ids) > $size;
            $ids = array_slice($ids, 0, $size);
            $reviewed = $this->review($actor, $this->load($this->access->visibleProposalIds($actor, $ids)));

            foreach ($ids as $position => $id) {
                $cursor = $id;
                $scanned++;
                $candidate = $reviewed[$id] ?? null;
                if ($candidate !== null && ($risk === null || $candidate['summary']['risk'] === $risk->value)) {
                    $found[] = $candidate;
                }
                if (count($found) === $limit) {
                    $hasMore = $hasMore || $position < count($ids) - 1;

                    break;
                }
            }
        }

        return ['groups' => $this->groups($found), 'next_cursor' => $hasMore ? $cursor : null];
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
            ...($shouldIncludeDiff ? ['diff' => $this->diff($reviewed[0]['files'])] : []),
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
        $reviewed = $this->review($actor, $this->load($this->access->visibleProposalIds($actor, $ids)));
        if (count($reviewed) !== count($ids)) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'A proposal is not open for review in your perimeter. List them with instituta_reviews. Agent lessons are reviewed on their own page.');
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

        $blocks = $this->access->asPerson($actor, fn (PerimeterData $perimeter): array => $this->eligibility->blocks($perimeter, $actor->person,
            $entries->filter(fn (Proposal $entry): bool => $entry->batch_id === null || $this->proposals->batchDocuments($perimeter, $entry) !== null)->values()));
        $described = $this->summaries->withLines($actor->keyPerimeter, $entries->filter(static fn (Proposal $entry): bool => array_key_exists($entry->id, $blocks))->values());

        $reviewed = [];
        foreach ($entries as $entry) {
            if (isset($described[$entry->id])) {
                $reviewed[$entry->id] = ['entry' => $entry, ...$described[$entry->id], 'block' => $blocks[$entry->id]];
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

    /** @return Builder<Proposal> */
    private function openEntries(McpReviewActorData $actor, bool $isLesson = false): Builder
    {
        return Proposal::query()->visibleIn($actor->keyPerimeter)->open()->reviewEntries()
            ->whereLike('path', AgentLessonService::PATH_PREFIX.'%', not: ! $isLesson);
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
