<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\PrepareReviewDecisionsAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Database\StablePaginationScope;
use App\Enums\GapReportStatusEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Models\ApiKey;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Proposal;
use App\Models\ProposalCitation;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Single proposal query path for API, MCP and the human review UI.
 *
 * API/MCP summaries never include body; UI detail may include body for owners/members.
 *
 * @phpstan-import-type QueueEntry from AgentLessonQueueService
 */
final class ProposalQueryService
{
    /** Lists never show a body, and one body can be larger than the rest of the page. */
    private const array LIST_COLUMNS = [
        'id', 'organisation_id', 'source_id', 'batch_id', 'scope_type', 'scope_id', 'status', 'action', 'stable_key', 'title',
        'path', 'area', 'section_anchor', 'base_content_hash', 'frontmatter_changes', 'proposed_by_principal_id',
        'materialisation_status', 'remote_branch', 'remote_pr_url', 'materialised_commit', 'materialisation_error',
        'created_at', 'updated_at',
    ];

    /** Everything on one page fits in one decision set. */
    public const int UI_PAGE_SIZE = PrepareReviewDecisionsAction::MAX_DOCUMENTS;

    /** Open proposals for one item that are named as competing. More would not change a decision. */
    private const int MAX_RIVALS = 50;

    public function __construct(
        private readonly ContractAuditService $audit = new ContractAuditService,
    ) {}

    /**
     * @return Collection<int, Proposal>
     */
    public function modelsInPerimeter(PerimeterData $perimeter, ?ProposalStatusEnum $status = null, int $limit = 100): Collection
    {
        return $this->newestVisibleModels($this->baseQuery($perimeter, $status), $perimeter, $limit);
    }

    /**
     * The newest candidates across the scopes in the browser's change list, before risk is computed.
     *
     * @return Collection<int, Proposal>
     */
    public function modelsForRiskFilter(PerimeterData $perimeter, int $limit): Collection
    {
        $own = $this->modelsInPerimeter($perimeter, ProposalStatusEnum::Open, $limit);
        if ($perimeter->scopeType === ScopeTypeEnum::Product) {
            return $own;
        }

        $products = $this->listed(Proposal::query()->belowForReview($perimeter, isLesson: false), ProposalStatusEnum::Open);

        return $own->concat($this->newestVisibleModels($products, $perimeter, $limit))
            ->sortBy([['created_at', 'desc'], ['id', 'desc']])->take($limit)->values();
    }

    /**
     * @param  Builder<Proposal>  $entries
     * @return Collection<int, Proposal>
     */
    private function newestVisibleModels(Builder $entries, PerimeterData $perimeter, int $limit): Collection
    {
        return $entries->orderByDesc('created_at')
            ->tap(new StablePaginationScope('desc'))
            ->lazy($limit + 1)
            ->filter(fn (Proposal $proposal): bool => $this->canSeeEntry($perimeter, $proposal))
            ->take($limit)
            ->collect();
    }

    public function countInPerimeter(PerimeterData $perimeter, ?ProposalStatusEnum $status = null): int
    {
        $entries = $this->baseQuery($perimeter, $status);

        return (clone $entries)->whereNull('batch_id')->count()
            + $entries->whereNotNull('batch_id')->lazyById()
                ->filter(fn (Proposal $proposal): bool => $this->canSeeEntry($perimeter, $proposal))->count();
    }

    /**
     * @return array{proposals: list<array<string, mixed>>, next_cursor: string|null}
     */
    public function list(
        PerimeterData $perimeter,
        ApiKey $apiKey,
        ?ProposalStatusEnum $status,
        string $surface,
        ?string $cursor = null,
        int $limit = 25,
    ): array {
        $query = $this->baseQuery($perimeter, $status)->orderBy('id');

        if ($cursor !== null && $cursor !== '') {
            $query->where('id', '>', $cursor);
        }

        /** @var Collection<int, Proposal> $proposals */
        $proposals = $query->lazyById($limit + 2)
            ->filter(fn (Proposal $proposal): bool => $this->canSeeEntry($perimeter, $proposal))
            ->take($limit + 1)
            ->collect();
        $hasMore = $proposals->count() > $limit;
        $page = $proposals->take($limit);

        /** @var list<string> $itemIds */
        $itemIds = array_values($page->pluck('id')->all());

        $this->audit->recordRead(
            toolOrEndpoint: $surface === 'mcp' ? 'instituta_list_proposals' : 'GET /proposals',
            perimeter: $perimeter,
            apiKey: $apiKey,
            itemIds: $itemIds,
        );

        return [
            'proposals' => array_values(
                $page->map(fn (Proposal $proposal): array => $this->toSummary($proposal))->all(),
            ),
            'next_cursor' => $hasMore ? $page->last()?->id : null,
        ];
    }

    /**
     * Human UI list (no contract_calls audit; no body).
     *
     * @param  list<string>|null  $entryIds  Only these entries, for a filter the database cannot apply.
     * @return CursorPaginator<int, array<string, mixed>>
     */
    public function listForUi(PerimeterData $perimeter, ?ProposalStatusEnum $status = null, string $search = '', ?array $entryIds = null, ?bool $isLesson = null, ?GapReportStatusEnum $gapStatus = null): CursorPaginator
    {
        $filter = static fn (Builder $entries): Builder => $entries
            ->when($isLesson !== null, static fn (Builder $entries) => $entries->whereLike('path', AgentLessonService::PATH_PREFIX.'%', not: $isLesson === false))
            ->when($entryIds !== null, static fn (Builder $entries) => $entries->whereKey($entryIds ?? []))
            ->when($search !== '', static fn (Builder $entries) => $entries->where(static fn (Builder $matches) => $matches->whereLike('title', '%'.$search.'%')
                ->orWhereLike('path', '%'.$search.'%')->orWhereLike('stable_key', '%'.$search.'%')));
        $queries = [$filter($this->baseQuery($perimeter, $status))];
        if ($perimeter->scopeType !== ScopeTypeEnum::Product) {
            // A query of its own, because one with an OR over both scopes reads every open proposal on MySQL.
            $queries[] = $filter($this->listed(Proposal::query()->belowForReview($perimeter, $isLesson), $status));
        }

        $cursor = $this->usableCursor(CursorPaginator::resolveCurrentCursor());
        $rows = $this->rowsBeside($perimeter, $queries, $cursor, $gapStatus, $search);
        if ($cursor !== null && $rows === []) {
            // Everything on this page has been decided since. The newest entries are more use than an empty list.
            $cursor = null;
            $rows = $this->rowsBeside($perimeter, $queries, null, $gapStatus, $search);
        }

        return (new CursorPaginator($rows, self::UI_PAGE_SIZE, $cursor, [
            'path' => Paginator::resolveCurrentPath(), 'parameters' => ['created_at', 'id'],
        ]))->withQueryString();
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, QueueEntry>
     */
    public function lessonQueueEntries(PerimeterData $perimeter, User $person, array $ids): array
    {
        return iterator_to_array($this->scanLessonQueue($perimeter, $person, $ids));
    }

    /**
     * Check draft visibility and review blocks a page at a time even when ranking the whole queue.
     *
     * @param  list<string>|null  $ids
     * @return iterable<string, QueueEntry>
     */
    public function scanLessonQueue(PerimeterData $perimeter, User $person, ?array $ids = null): iterable
    {
        $query = $perimeter->scopeType === ScopeTypeEnum::Product
            ? Proposal::query()->visibleIn($perimeter, $ids)
            : Proposal::query()->lessonsBelow($perimeter);
        $service = app(AgentLessonDecisionService::class);
        $entries = $query->open()->reviewEntries()
            ->whereLike('path', AgentLessonService::PATH_PREFIX.'%')
            ->when($ids !== null, static fn (Builder $query): Builder => $query->whereKey($ids))
            ->with(['source', 'apiKey.creator', 'proposedByPrincipal'])->lazyById(self::UI_PAGE_SIZE);
        foreach ($entries->chunk(self::UI_PAGE_SIZE) as $page) {
            $batch = $page->collect();
            $drafts = $service->drafts($perimeter, $batch);
            $blocks = $service->blocks($perimeter, $person, $batch, $drafts);
            foreach ($batch as $entry) {
                yield $entry->id => ['entry' => $entry, 'draft' => $drafts[$entry->id] ?? null, 'block' => $blocks[$entry->id] ?? null];
            }
        }
    }

    /**
     * One page of entries and one more, read from the cursor on, so a deep page costs as much as the first.
     *
     * @param  list<Builder<Proposal>>  $queries  Each gives its own page, and the page of the list is the first part of both.
     * @return list<array<string, mixed>>
     */
    private function rowsBeside(PerimeterData $perimeter, array $queries, ?Cursor $cursor, ?GapReportStatusEnum $gapStatus, string $search): array
    {
        $isForward = $cursor === null || $cursor->pointsToNextItems();
        $rows = array_merge(...array_map(fn (Builder $query): array => $this->rowsOf($perimeter, clone $query, $cursor, $isForward), $queries));
        if ($gapStatus !== null) {
            $rows = array_merge($rows, app(GapReportQueryService::class)->rowsBesideForUi($perimeter, $gapStatus, $search, $cursor, $isForward, self::UI_PAGE_SIZE + 1));
        }
        usort($rows, static fn (array $first, array $second): int => ($isForward ? -1 : 1) * ([$first['created_at'], $first['id']] <=> [$second['created_at'], $second['id']]));

        return array_slice($rows, 0, self::UI_PAGE_SIZE + 1);
    }

    /**
     * @param  Builder<Proposal>  $query
     * @return list<array<string, mixed>>
     */
    private function rowsOf(PerimeterData $perimeter, Builder $query, ?Cursor $cursor, bool $isForward): array
    {
        if ($cursor !== null) {
            $createdAt = Carbon::parse((string) $cursor->parameter('created_at'))->setTimezone(config()->string('app.timezone'));
            $beyond = $isForward ? '<' : '>';
            // The first condition repeats the second as one range that the ordered index can start from.
            $query->where('proposals.created_at', $beyond.'=', $createdAt)->where(static fn (Builder $position): Builder => $position
                ->where('proposals.created_at', $beyond, $createdAt)->orWhere('proposals.id', $beyond, $cursor->parameter('id')));
        }

        $direction = $isForward ? 'desc' : 'asc';

        // A batch contributes a row only after checking all of its entries against the perimeter.
        // The lazy collection reads one row past the page, so a chunk of that size runs one query.
        return array_values($query->orderBy('created_at', $direction)->orderBy('id', $direction)->lazy(self::UI_PAGE_SIZE + 2)
            ->filter(fn (Proposal $proposal): bool => $this->canSeeEntry($perimeter, $proposal))
            ->take(self::UI_PAGE_SIZE + 1)
            ->map(fn (Proposal $proposal): array => [
                ...$this->toUiRow($perimeter, $proposal, includeBody: false),
                'is_lesson' => AgentLessonService::isReservedPath($proposal->path),
            ])
            ->all());
    }

    /** The cursor comes from the address bar, so a damaged one opens the first page. */
    private function usableCursor(?Cursor $cursor): ?Cursor
    {
        $position = $cursor?->toArray() ?? [];

        return Str::isUuid($position['id'] ?? null) && is_string($position['created_at'] ?? null)
            && Carbon::canBeCreatedFromFormat($position['created_at'], DATE_ATOM) ? $cursor : null;
    }

    /**
     * @return Builder<Proposal>
     */
    private function baseQuery(PerimeterData $perimeter, ?ProposalStatusEnum $status): Builder
    {
        return $this->listed(Proposal::query()->visibleIn($perimeter), $status);
    }

    /**
     * @param  Builder<Proposal>  $entries
     * @return Builder<Proposal>
     */
    private function listed(Builder $entries, ?ProposalStatusEnum $status): Builder
    {
        return $entries
            ->select(self::LIST_COLUMNS)
            ->reviewEntries()
            ->when(
                $status instanceof ProposalStatusEnum,
                fn ($query) => $query->where('status', $status),
            );
    }

    /**
     * Perimeter-scoped Eloquent model for status updates.
     */
    public function findInPerimeter(PerimeterData $perimeter, string $proposalId): ?Proposal
    {
        return Proposal::query()
            ->reviewEntries()
            ->visibleIn($perimeter, [$proposalId])
            ->first();
    }

    /**
     * @param  list<string>|null  $proposalIds  Known proposals, checked exactly. Only these include proposals of the products below.
     * @return Builder<Proposal> Proposals reviewers can write within the active scope.
     */
    public function forDecision(PerimeterData $perimeter, ?array $proposalIds = null): Builder
    {
        $entries = app(BrainPerimeterQueryService::class)->restrict(Proposal::query()->reviewEntries(), $perimeter, BrainResourceRegistryService::WRITE, recordIds: $proposalIds);

        return $proposalIds === null
            ? $entries->where('scope_type', $perimeter->scopeType)->where('scope_id', $perimeter->scopeId)
            : app(LessonReviewScopeService::class)->restrictKnown($entries, $perimeter);
    }

    /**
     * Human UI detail (may include body).
     *
     * @return array<string, mixed>|null
     */
    public function findForUi(PerimeterData $perimeter, string $proposalId): ?array
    {
        $proposal = $this->findInPerimeter($perimeter, $proposalId);

        if ($proposal === null) {
            return null;
        }

        $row = $this->toUiRow($perimeter, $proposal, includeBody: true);
        if ($proposal->batch_id === null) {
            return $row;
        }

        $documents = $this->batchDocuments($perimeter, $proposal);
        if ($documents === null) {
            return null;
        }

        $row['title'] = __('Native document batch').' ('.$documents->count().')';
        $row['frontmatter_changes'] = null;
        $row['body'] = $documents->map(function (Proposal $document): string {
            $lines = [
                $document->path,
                'Title = '.json_encode($document->title, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                'Area = '.json_encode($document->area, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            ];
            foreach ($document->frontmatter_changes ?? [] as $field => $value) {
                if (is_string($value)) {
                    $lines[] = $field.' = '.$value;
                }
            }

            $body = str_replace(["\r\n", "\r"], "\n", $document->body ?? '');

            return implode("\n", [...$lines, '', '    '.str_replace("\n", "\n    ", $body)]);
        })->implode("\n\n--------------------\n\n");

        return $row;
    }

    private function canSeeEntry(PerimeterData $perimeter, Proposal $proposal): bool
    {
        if ($proposal->batch_id === null) {
            return true;
        }

        $batch = $this->batchRows($proposal);

        return $this->readableBatchRows($perimeter, $proposal, clone $batch)->count() === $batch->count();
    }

    /** @return Collection<int, Proposal>|null Complete batch, or null if any document is outside the perimeter. */
    public function batchDocuments(PerimeterData $perimeter, Proposal $head): ?Collection
    {
        $batch = $this->batchRows($head);
        $documents = $this->readableBatchRows($perimeter, $head, clone $batch)->orderBy('operation_id')->get();

        return $documents->isNotEmpty() && $documents->count() === $batch->count() ? $documents : null;
    }

    /**
     * @param  Builder<Proposal>  $batch
     * @return Builder<Proposal>
     */
    private function readableBatchRows(PerimeterData $perimeter, Proposal $head, Builder $batch): Builder
    {
        $ids = array_values((clone $batch)->pluck('id')->all());

        return $head->scope_type === $perimeter->scopeType && $head->scope_id === $perimeter->scopeId
            ? $batch->visibleIn($perimeter, $ids)
            : $batch->reviewableIn($perimeter, $ids);
    }

    /** @return Builder<Proposal> */
    private function batchRows(Proposal $head): Builder
    {
        return Proposal::query()->where('batch_id', $head->batch_id)->where('organisation_id', $head->organisation_id)
            ->where('source_id', $head->source_id);
    }

    /**
     * Public contract shape: never includes body.
     *
     * @return array<string, mixed>
     */
    public function toSummary(Proposal $proposal): array
    {
        return [
            'id' => $proposal->id,
            'status' => $proposal->status->value,
            'action' => $proposal->action->value,
            'stable_key' => $proposal->stable_key,
            'title' => $proposal->title,
            'trust' => TrustLevelEnum::Untrusted->value,
            'path' => $proposal->path,
            'area' => $proposal->area,
            'section_anchor' => $proposal->section_anchor,
            'base_content_hash' => $proposal->base_content_hash,
            'frontmatter_changes' => $proposal->frontmatter_changes,
            'scope_type' => $proposal->scope_type->value,
            'scope_id' => $proposal->scope_id,
            'source_id' => $proposal->source_id,
            'proposed_by_principal_id' => $proposal->proposed_by_principal_id,
            'created_at' => $proposal->created_at?->toIso8601String(),
            'updated_at' => $proposal->updated_at?->toIso8601String(),
        ];
    }

    /**
     * The summary returned right after opening a proposal, plus the other open proposals that
     * change the same item (the whole item, or the same section), so the author and the person
     * deciding know two changes compete for the same content.
     *
     * @return array<string, mixed>
     */
    public function toProposedSummary(PerimeterData $perimeter, Proposal $proposal): array
    {
        $summary = $this->toSummary($proposal);
        if ($proposal->materialisation_status === ProposalMaterialisationStatusEnum::Applied) {
            $summary['status'] = 'applied';
            $summary['revision_id'] = $proposal->item_revision_id;
            $itemId = $this->publishedItemId($proposal);
            if ($itemId !== null) {
                $summary['item_id'] = $itemId;
            }
            $summary['trust'] = $this->publishedTrust($proposal);
            if ($proposal->action !== ProposalActionEnum::Delete && ! AgentLessonService::isReservedPath($proposal->path)) {
                $summary['keyword_indexing'] = 'ready';
                $summary['semantic_indexing'] = config('ai.embeddings.enabled') ? 'pending' : 'disabled';
            }
        } elseif ($proposal->source()->useWritePdo()->where('provider', SourceProviderEnum::Native)->exists()) {
            $summary['review_url'] = route('review.proposals.show', $proposal);
        }

        if (in_array($summary['status'], ['open', 'applied', 'rejected'], true)) {
            $summary['outcome'] = match (true) {
                $proposal->getAttribute('publication_method') === 'direct' => 'applied_directly',
                $summary['status'] === 'applied' => 'applied_after_review',
                $summary['status'] === 'rejected' => 'rejected_after_review',
                default => 'queued_for_review',
            };
        }
        $summary['routing_reason'] = $proposal->getAttribute('native_routing_reason')
            ?? (array_key_exists('review_url', $summary) || $summary['status'] === 'applied' ? 'unknown' : 'repository_review');

        return [
            ...$summary,
            'overlapping_open_proposals' => $this->overlappingOpenProposalIds($perimeter, $proposal),
        ];
    }

    /**
     * @param  non-empty-list<Proposal>  $proposals
     * @return array<string, mixed>
     */
    public function toBatchSummary(PerimeterData $perimeter, array $proposals): array
    {
        return [
            ...$this->toProposedSummary($perimeter, $proposals[0]),
            'documents' => array_map(fn (Proposal $document): array => [
                'id' => $document->id,
                'stable_key' => $document->stable_key,
                'path' => $document->path,
                'status' => $document->materialisation_status === ProposalMaterialisationStatusEnum::Applied ? 'applied' : $document->status->value,
                'trust' => $this->publishedTrust($document),
                ...($document->item_revision_id === null ? [] : [
                    'revision_id' => $document->item_revision_id,
                    ...(($itemId = $this->publishedItemId($document)) === null ? [] : ['item_id' => $itemId]),
                ]),
            ], $proposals),
        ];
    }

    /** The published item UUID, so a caller can cite evidence without a second read. */
    private function publishedItemId(Proposal $proposal): ?string
    {
        if ($proposal->item_revision_id === null) {
            return null;
        }

        $itemId = ItemRevision::query()->useWritePdo()->whereKey($proposal->item_revision_id)->value('item_id');

        return is_string($itemId) ? $itemId : null;
    }

    /** Drafts have no published trust. A source demotion also caps the response on replay. */
    private function publishedTrust(Proposal $proposal): string
    {
        if ($proposal->item_revision_id === null) {
            return TrustLevelEnum::Untrusted->value;
        }

        $revision = app(SourceTrustService::class)->withCurrentLevel(ItemRevision::query()->select(['id', 'source_id', 'trust_level']))
            ->where('organisation_id', $proposal->organisation_id)->where('source_id', $proposal->source_id)
            ->whereNotNull('native_action')->whereNull('withdrawn_at')->find($proposal->item_revision_id);
        $trust = TrustLevelEnum::tryFrom((string) $revision?->getRawOriginal('trust_level')) ?? TrustLevelEnum::Untrusted;
        $ceiling = TrustLevelEnum::tryFrom((string) $revision?->getAttribute(SourceTrustService::CURRENT_LEVEL_ATTRIBUTE)) ?? TrustLevelEnum::Untrusted;

        return $trust->cappedBy($ceiling)->value;
    }

    /**
     * @return list<string>
     */
    public function overlappingOpenProposalIds(PerimeterData $perimeter, Proposal $proposal): array
    {
        return $this->overlapping($perimeter, new Collection([$proposal]))[$proposal->id];
    }

    /**
     * The other open proposals for the same item, or for the same section, that the perimeter may
     * read. One access check covers all of them, however many proposals compete.
     *
     * @param  Collection<int, Proposal>  $proposals
     * @return array<string, list<string>> By proposal ID, oldest first.
     */
    public function overlapping(PerimeterData $perimeter, Collection $proposals): array
    {
        $rivals = $proposals->unique(self::changedPlace(...))->mapWithKeys(static fn (Proposal $proposal): array => [
            self::changedPlace($proposal) => array_values(Proposal::query()->useWritePdo()
                ->where('organisation_id', $proposal->organisation_id)
                ->where('source_id', $proposal->source_id)
                ->where('stable_key', $proposal->stable_key)
                ->where('status', ProposalStatusEnum::Open)
                ->when($proposal->section_anchor !== null, fn ($query) => $query->where(function ($inner) use ($proposal): void {
                    $inner->whereNull('section_anchor')->orWhere('section_anchor', $proposal->section_anchor);
                }))
                ->orderByDesc('id')->limit(self::MAX_RIVALS)->pluck('id')->all()),
        ]);
        // A proposal competes only when its place has another one, so most need no access check.
        $contested = array_values(array_unique(array_merge(...array_values($rivals->filter(static fn (array $ids): bool => count($ids) > 1)->all()))));
        $visible = $contested === [] ? [] : Proposal::query()->visibleIn($perimeter, $contested)->orderBy('created_at')->orderBy('id')->pluck('id')->all();

        return $proposals->mapWithKeys(static fn (Proposal $proposal): array => [
            $proposal->id => array_values(array_diff(array_intersect($visible, $rivals->get(self::changedPlace($proposal)) ?? []), [$proposal->id])),
        ])->all();
    }

    private static function changedPlace(Proposal $proposal): string
    {
        return $proposal->source_id.'|'.$proposal->stable_key.'|'.$proposal->section_anchor;
    }

    /**
     * The evidence of a draft made from a gap (#753). The perimeter hides the proposal from anyone who cannot read all of it.
     *
     * @return list<array{id: string, title: string, path: string, anchor: string, quote: string|null, trust: string, publication_method: string, has_changed: bool}>
     */
    private function citations(PerimeterData $perimeter, Proposal $proposal): array
    {
        $citations = ProposalCitation::query()->where('proposal_id', $proposal->id)->orderBy('id')->get();
        $items = Item::query()->withinPerimeter($perimeter)->whereKey($citations->pluck('item_id')->unique()->all())->with('source')->get()->keyBy('id');
        $revisionIds = $citations->filter(fn (ProposalCitation $citation): bool => $items->has($citation->item_id))
            ->map(static fn (ProposalCitation $citation): ?string => $citation->item_revision_id)->all();
        $revisionIds = array_values(array_unique(array_filter($revisionIds, is_string(...))));
        $provenance = app(NativePublicationProvenanceService::class)->forRevisions($proposal->organisation_id, $revisionIds);
        $scan = app(ProposalTextScanService::class);
        $rows = [];

        foreach ($citations as $citation) {
            $item = $items->get($citation->item_id);
            if ($item === null) {
                continue;
            }

            $section = ItemSection::query()->where('item_id', $item->id)->where('anchor', $citation->anchor)->first();
            $rows[] = [
                'id' => $citation->id,
                'title' => $item->title,
                'path' => $item->path,
                'anchor' => $citation->anchor,
                'quote' => $citation->quote === null ? null : $scan->visible($citation->quote),
                'trust' => $item->trust_level->cappedBy($item->source->trust_level ?? TrustLevelEnum::Untrusted)->value,
                'publication_method' => $provenance[$citation->item_revision_id ?? ''] ?? ($item->source?->provider === SourceProviderEnum::Native ? 'unknown' : 'source_sync'),
                'has_changed' => ItemSection::hashOf($section?->markdown) !== $citation->section_hash,
            ];
        }

        return $rows;
    }

    /**
     * Inertia UI row: materialisation fields; optional body on detail only.
     *
     * @return array<string, mixed>
     */
    public function toUiRow(PerimeterData $perimeter, Proposal $proposal, bool $includeBody): array
    {
        $row = [
            'id' => $proposal->id,
            'status' => $proposal->status->value,
            'action' => $proposal->action->value,
            'stable_key' => $proposal->stable_key,
            'title' => $proposal->batch_id === null ? $proposal->title : __('Native document batch'),
            'path' => $proposal->path,
            'area' => $proposal->area,
            'section_anchor' => $proposal->section_anchor,
            'source_id' => $proposal->source_id,
            'materialisation_status' => $proposal->materialisation_status?->value,
            'remote_branch' => $proposal->remote_branch,
            'remote_pr_url' => $proposal->remote_pr_url,
            'materialised_commit' => $proposal->materialised_commit,
            'materialisation_error' => $proposal->materialisation_error,
            'created_at' => $proposal->created_at?->toIso8601String(),
            'updated_at' => $proposal->updated_at?->toIso8601String(),
        ];

        if ($includeBody) {
            $proposal->loadMissing(['proposedByPrincipal', 'apiKey']);
            $row['body'] = $proposal->body;
            $row['decision_note'] = $proposal->decision_note;
            $row['frontmatter_changes'] = $proposal->frontmatter_changes;
            $row['base_content_hash'] = $proposal->base_content_hash;
            $row['base_commit'] = $proposal->base_commit;
            $row['merged_at'] = $proposal->merged_at?->toIso8601String();
            $row['proposed_by'] = [
                'name' => $proposal->proposedByPrincipal?->name,
                'type' => $proposal->proposedByPrincipal?->type->value,
                'key_name' => $proposal->apiKey?->name,
            ];
            $row['overlapping_open_proposals'] = $this->overlappingOpenProposalIds($perimeter, $proposal);
            $row['citations'] = $this->citations($perimeter, $proposal);
        }

        return $row;
    }
}
