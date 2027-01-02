<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\DecideGapReportAction;
use App\Actions\ProposeBrainChangeAction;
use App\Actions\RetryProposalMaterialisationAction;
use App\Actions\UpdateProposalStatusAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Data\AgentLessonData;
use App\Data\ProposeBrainChangeData;
use App\Data\UpdateProposalStatusData;
use App\Database\ReadRecoveringMySqlConnection;
use App\Enums\AgentLessonSignalEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalRiskEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\ReviewDecisionEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Brain\IndexBrainProposalsRequest;
use App\Http\Requests\Brain\RetryBrainProposalRequest;
use App\Http\Requests\Brain\StoreBrainProposalRequest;
use App\Http\Requests\Brain\UpdateBrainProposalStatusRequest;
use App\Models\AgentLesson;
use App\Models\Item;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\User;
use App\Services\AgentLessonCaseService;
use App\Services\AgentLessonDecisionService;
use App\Services\AgentLessonDraftGroupService;
use App\Services\AgentLessonEndingService;
use App\Services\AgentLessonQueueService;
use App\Services\AgentLessonReadinessService;
use App\Services\AgentLessonRecallService;
use App\Services\AgentLessonReviewCaseService;
use App\Services\AgentLessonReviewTimerService;
use App\Services\AgentLessonService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\GapReportQueryService;
use App\Services\LessonReviewScopeService;
use App\Services\NativePublishingPolicyService;
use App\Services\ProposalDiffService;
use App\Services\ProposalQueryService;
use App\Services\ProposalSummaryService;
use App\Services\ProposalTextScanService;
use App\Services\ProposerKeyService;
use App\Services\ReviewDecisionSetService;
use App\Services\SessionPerimeterService;
use App\Services\StepUp\InstitutaStepUpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use PDOException;

/**
 * Human UI to list and accept/reject write proposals (#55).
 */
final class ProposalsController extends Controller
{
    /** Keeps the rest of a group reachable after its draft was decided and, on rejection, deleted. */
    private const string SIMILAR_LESSONS = 'similar_lesson_proposals';

    private const int RISK_FILTERED_PROPOSALS = 100;

    public function __construct(
        private readonly SessionPerimeterService $sessions,
        private readonly ProposalQueryService $proposals,
        private readonly UpdateProposalStatusAction $updateStatus,
        private readonly ProposeBrainChangeAction $propose,
        private readonly ProposalDiffService $diffs,
        private readonly ProposalSummaryService $summaries,
        private readonly GapReportQueryService $gapReports,
        private readonly DecideGapReportAction $decideGap,
        private readonly AgentLessonDraftGroupService $lessonGroups,
        private readonly AgentLessonReviewTimerService $lessonTimer,
        private readonly AgentLessonEndingService $lessonEndings,
        private readonly LessonReviewScopeService $lessonScope,
        private readonly AgentLessonDecisionService $lessonDecisions,
        private readonly ReviewDecisionSetService $decisionSets,
        private readonly AgentLessonCaseService $lessonCases,
        private readonly AgentLessonReadinessService $readiness,
    ) {}

    public function index(IndexBrainProposalsRequest $request): Response
    {
        $perimeter = $this->sessions->optionalPerimeter($request);
        $kind = $request->reviewKind();
        $status = $request->statusFilter();
        $gapStatus = $request->gapStatusFilter();
        $isOwner = $perimeter?->role === RoleEnum::Owner;
        $shouldShowProposals = $kind !== 'gap' && ($gapStatus === null || $gapStatus === GapReportStatusEnum::Open);
        $hasProposalControls = $kind === 'all' || $kind === 'proposal';
        $person = $request->user();
        $policy = app(NativePublishingPolicyService::class);
        $canRankLessons = $perimeter !== null && $person instanceof User && $status === ProposalStatusEnum::Open
            && $kind === 'lesson' && app(InstitutaStepUpService::class)->allowsBrowserSession($request);
        $risk = $shouldShowProposals && $hasProposalControls ? $request->riskFilter() : null;
        $loadRisk = fn (): array => once(fn (): array => $perimeter === null || $risk === null ? [null, false] : $this->entriesWithRisk($perimeter, $risk));
        $loadQueue = fn (): ?array => once(fn (): ?array => $canRankLessons ? $this->lessonQueue($request, $perimeter, $person) : null);
        $search = $request->string('search')->trim()->substr(0, 200)->toString();
        $loadPage = fn (): array => $perimeter === null || $canRankLessons ? [null, false]
            : $this->loadReviewPage($perimeter, $status, $loadRisk()[0], $isOwner ? $gapStatus : null, $shouldShowProposals, $search, $request->lessonFilter());
        $rows = fn (): array => $loadQueue()['rows'] ?? $loadPage()[0]?->items() ?? [];
        $proposalRows = fn (): array => array_values(array_filter($rows(), static fn (mixed $row): bool => is_array($row) && isset($row['is_lesson'])));
        $isLegacyGaps = $request->routeIs('review.gaps.index');

        return Inertia::render($isLegacyGaps ? 'brain/gaps' : 'brain/proposals', [
            'proposals' => fn (): array => $perimeter === null || ! $shouldShowProposals ? [] : $this->withLessonLabels($perimeter, $proposalRows()),
            'gaps' => fn (): array => $gapStatus === null ? [] : array_values(array_filter($rows(), static fn (array $row): bool => ! isset($row['is_lesson']))),
            'hasGapLoadError' => fn (): bool => $gapStatus !== null && $loadPage()[1],
            'isOwner' => $isOwner,
            'lessonQueue' => fn (): ?array => ($queue = $loadQueue()) === null ? null : array_diff_key($queue, ['rows' => true, 'pagination' => true]),
            'risks' => fn (): array => $perimeter === null || ! $shouldShowProposals || ! $hasProposalControls || $status !== ProposalStatusEnum::Open ? [] : $this->summaries->risks($perimeter, array_values(array_filter(array_column($proposalRows(), 'id'), is_string(...)))),
            'riskFilter' => $risk?->value,
            'reviewKind' => $kind,
            'isRiskPartial' => fn (): bool => $loadRisk()[1],
            'similarLessonCounts' => fn (): array => $perimeter !== null && $shouldShowProposals && $status === ProposalStatusEnum::Open && $kind !== 'proposal' && app(InstitutaStepUpService::class)->allowsBrowserSession($request)
                ? $this->lessonGroups->similarCounts($perimeter)
                : [],
            'readyLessons' => fn (): array => $perimeter !== null && $person instanceof User && $shouldShowProposals && $status === ProposalStatusEnum::Open && $kind !== 'proposal' && app(InstitutaStepUpService::class)->allowsBrowserSession($request)
                ? $this->readyLessons($perimeter, $person)
                : [],
            'leftOut' => fn (): array => match (true) {
                $perimeter === null => [],
                $kind === 'gap' => $this->decisionSets->leftOut($perimeter, $request->session()->get(ReviewDecisionSetService::GAP_LEFT_OUT_SESSION_KEY, []), isGap: true),
                $shouldShowProposals => $this->decisionSets->leftOut($perimeter, $request->session()->get(ReviewDecisionSetService::LEFT_OUT_SESSION_KEY, [])),
                default => [],
            },
            'pagination' => function () use ($loadPage, $loadQueue): array {
                $page = $loadPage()[0];

                return $loadQueue()['pagination'] ?? ['previous' => $page?->previousPageUrl(), 'next' => $page?->nextPageUrl()];
            },
            'hasPerimeter' => $perimeter !== null,
            'statusFilter' => $gapStatus->value ?? $status->value,
            'canDecide' => $perimeter !== null && $perimeter->role !== RoleEnum::Guest,
            'canArchiveGaps' => $isOwner && app(InstitutaStepUpService::class)->allowsBrowserSession($request),
            'nativePublishing' => fn () => $perimeter === null || ! $hasProposalControls ? null : $policy->settings($perimeter),
            'nativePolicyRequests' => fn (): array => $perimeter === null || ! $hasProposalControls || ! $person instanceof User ? [] : $policy->policyRequests($perimeter, $person),
            'publishingScopeId' => $hasProposalControls ? $perimeter?->scopeId : null,
        ]);
    }

    /**
     * Read the list only when Inertia asks for it. Badge-only visits resolve their own aggregate.
     *
     * @param  list<string>|null  $riskIds
     * @return array{CursorPaginator<int, array<string, mixed>>|Paginator<int, covariant array<string, mixed>>|null, bool}
     */
    private function loadReviewPage(PerimeterData $perimeter, ProposalStatusEnum $status, ?array $riskIds, ?GapReportStatusEnum $gapStatus, bool $shouldShowProposals, string $search, ?bool $isLesson): array
    {
        return once(function () use ($perimeter, $status, $riskIds, $gapStatus, $shouldShowProposals, $search, $isLesson): array {
            $visibleGapStatus = $riskIds === null ? $gapStatus : null;
            $proposalPage = fn () => $this->proposals->listForUi($perimeter, $status, $search, $riskIds, $isLesson);
            if ($visibleGapStatus === null) {
                return [$shouldShowProposals ? $proposalPage() : null, false];
            }

            try {
                $page = $shouldShowProposals
                    ? $this->proposals->listForUi($perimeter, $status, $search, $riskIds, gapStatus: $visibleGapStatus)
                    : $this->gapReports->listForUi($perimeter, $visibleGapStatus, $search);

                return [$page, false];
            } catch (PDOException $exception) {
                if (! McpDatabaseTimeoutException::isDatabaseTimeout($exception)
                    && ($exception->errorInfo[1] ?? null) !== ReadRecoveringMySqlConnection::LOST_CONNECTION_DURING_QUERY) {
                    throw $exception;
                }

                report($exception);

                return [$shouldShowProposals ? $proposalPage() : null, true];
            }
        });
    }

    /** @return array<string, mixed> */
    private function lessonQueue(IndexBrainProposalsRequest $request, PerimeterData $perimeter, User $person): array
    {
        $filters = $request->lessonQueueFilters();
        $reader = 'web:'.$person->id.':'.$request->session()->getId().':'.$perimeter->scopeType->value.':'.$perimeter->scopeId;
        $queue = app(AgentLessonQueueService::class);
        $initial = fn (): iterable => $this->proposals->scanLessonQueue($perimeter, $person);
        $reload = fn (array $ids): array => $this->proposals->lessonQueueEntries($perimeter, $person, array_values($ids));
        $cursor = $request->validated('lesson_cursor');
        try {
            $page = $queue->page($reader, $filters, $cursor, ProposalQueryService::UI_PAGE_SIZE, $initial, $reload);
        } catch (ContractException) {
            $page = $queue->page($reader, $filters, null, ProposalQueryService::UI_PAGE_SIZE, $initial, $reload);
        }

        $products = $page['products'];
        if ($cursor !== null) {
            // Product filters must describe this reader's current perimeter, never cached names.
            foreach ($initial() as $candidate) {
                if ($candidate['draft'] !== null) {
                    $products[$candidate['draft']['lesson']->product_id] = $candidate['draft']['text']['product_name'];
                }

                if (count($products) === AgentLessonQueueService::SNAPSHOT_LIMIT) {
                    break;
                }
            }
        }
        asort($products);
        $url = static fn (?string $value): ?string => $value === null ? null
            : route('review.proposals.index', [...$request->except(['cursor', 'lesson_cursor']), 'lesson_cursor' => $value]);
        $rows = [];
        foreach ($page['entries'] as $id => $entry) {
            $rows[] = [
                ...$this->proposals->toUiRow($perimeter, $entry['entry'], includeBody: false),
                'is_lesson' => true,
                'queue_rank' => $page['ranks'][$id] ?? null,
                'is_bulk_eligible' => $entry['draft'] !== null && ($entry['block'] === null || ReviewDecisionSetService::isRejectableDespite($entry['block'], ReviewDecisionEnum::Reject)),
            ];
        }

        return [
            'rows' => $rows, 'filters' => $filters->values(), 'products' => $products, 'activities' => AgentLessonData::ACTIVITIES,
            'signals' => array_column(AgentLessonSignalEnum::cases(), 'value'),
            'available' => $page['available'], 'total' => $page['total'],
            'pagination' => ['previous' => $url($page['previous_cursor']), 'next' => $url($page['next_cursor'])],
        ];
    }

    /** @return list<array{proposal_id: string, takeaway: string, product_name: string, cases: int, helped: int, repeats: int, new_mistakes: int}> */
    private function readyLessons(PerimeterData $perimeter, User $person): array
    {
        return array_values(array_map(static fn (array $ready): array => [
            'proposal_id' => $ready['lesson']->proposal_id,
            'takeaway' => app(ProposalTextScanService::class)->visible($ready['lesson']->takeaway),
            'product_name' => $ready['product_name'],
            'cases' => count($ready['cases']),
            'helped' => count($ready['better_results']),
            'repeats' => $ready['repeats'],
            'new_mistakes' => $ready['new_mistakes'],
        ], $this->readiness->list($perimeter, $person)[0]));
    }

    /**
     * Every lesson has the same stored title, so its row shows the takeaway and the product.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function withLessonLabels(PerimeterData $perimeter, array $rows): array
    {
        $labels = $this->lessonDecisions->labels($perimeter, array_column(array_filter($rows, static fn (array $row): bool => $row['is_lesson'] === true), 'id'));

        return array_values(array_map(static fn (array $row): array => [
            ...$row, 'title' => $labels[$row['id']]['takeaway'] ?? $row['title'], 'product_name' => $labels[$row['id']]['product_name'] ?? null,
            'is_text_hidden' => isset($labels[$row['id']]) && $labels[$row['id']]['takeaway'] === null,
        ], $rows));
    }

    /**
     * Risk is computed on read, so the filter looks at the newest open proposals only.
     *
     * @return array{list<string>, bool}
     */
    private function entriesWithRisk(PerimeterData $perimeter, ProposalRiskEnum $risk): array
    {
        $newest = $this->proposals->modelsForRiskFilter($perimeter, self::RISK_FILTERED_PROPOSALS + 1);
        $ids = array_values($newest->take(self::RISK_FILTERED_PROPOSALS)->map(static fn (Proposal $proposal): string => $proposal->id)->all());

        return [array_keys($this->summaries->risks($perimeter, $ids), $risk->value, true), $newest->count() > self::RISK_FILTERED_PROPOSALS];
    }

    public function show(Request $request, string $proposal): Response|RedirectResponse
    {
        $perimeter = $this->lessonScope->forPage($this->sessions->requirePerimeter($request), $proposal);

        $row = $this->proposals->findForUi($perimeter, $proposal);
        if ($row === null) {
            $alias = Proposal::query()->visibleIn($perimeter, [$proposal])->whereNotNull('canonical_proposal_id')->first();
            abort_if($alias === null || $alias->canonical_proposal_id === null, 404);
            $canonical = $this->proposals->findInPerimeter($perimeter, $alias->canonical_proposal_id);
            $lessons = app(AgentLessonService::class);
            $draft = $canonical === null ? null : $lessons->forProposal($canonical);
            abort_unless($draft !== null && $lessons->isReadable($perimeter, $draft) && $lessons->hasReadableEvidence($draft, $perimeter), 404);

            return redirect()->route('review.proposals.show', $draft->proposal_id);
        }

        $model = $this->proposals->findInPerimeter($perimeter, $proposal);
        $isNative = $model?->source()->where('provider', SourceProviderEnum::Native)->exists() === true;
        $hasReview = $model !== null && (! $isNative
            || app(BrainPerimeterQueryService::class)->restrict(Proposal::query(), $perimeter, BrainResourceRegistryService::REVIEW, recordIds: [$model->id])->exists());
        $retryAttempt = $perimeter->role !== RoleEnum::Guest
            && $model?->status === ProposalStatusEnum::Accepted
            && $model->materialisation_status === ProposalMaterialisationStatusEnum::Failed
            && $model->source()->syncable()->exists()
            && $this->proposals->forDecision($perimeter, [$model->id])->exists()
            ? $model->materialisation_attempt
            : null;

        $isLesson = $model !== null && $isNative && AgentLessonService::isReservedPath($model->path);
        $lessons = app(AgentLessonService::class);
        $canReviewLesson = $isLesson && $hasReview
            && app(InstitutaStepUpService::class)->allowsBrowserSession($request)
            && $this->proposals->forDecision($perimeter, [$model->id])->exists();
        $stored = $canReviewLesson
            ? match ($model->action) {
                ProposalActionEnum::Create => $lessons->forProposal($model),
                ProposalActionEnum::Delete => $model->source_id === null ? null : $lessons->forRevision(
                    $model->organisation_id, $model->source_id, $model->stable_key, $model->base_revision_id,
                ),
                default => null,
            }
        : null;
        $isLessonHidden = $stored !== null && ! $lessons->isReadable($perimeter, $stored);
        $lesson = $isLessonHidden ? null : $stored;
        $isDiscardOnly = $isLessonHidden && $lessons->isOriginGone($stored);
        $removable = $isDiscardOnly ? $stored : $lesson;

        $removalTarget = $model?->status === ProposalStatusEnum::Accepted && $model->action === ProposalActionEnum::Create && $removable?->item_id !== null
            ? app(BrainPerimeterQueryService::class)->restrict(Item::query(), $perimeter, BrainResourceRegistryService::DELETE)->find($removable->item_id)
            : null;
        $caseService = app(AgentLessonReviewCaseService::class);
        $cases = $lesson === null || ($model->status !== ProposalStatusEnum::Open && $lesson->suspended_at === null) ? []
            : ($caseService->visible($perimeter, collect([$lesson]))[$lesson->id] ?? []);
        $review = $lesson === null ? null : $lessons->review($lesson, $perimeter, cases: $cases);
        if ($review !== null) {
            $review['cases'] = $caseService->forBrowser($cases);
        }
        $isLessonEvidenceUnavailable = $review !== null && $review['evidence'] === null;
        $isLessonSuspended = $stored?->suspended_at !== null;
        $lessonRecallStatus = $model !== null && $stored?->isPublishedBy($model)
            ? app(AgentLessonRecallService::class)->status($stored, $perimeter)->value
            : null;

        // A published lesson whose text this reviewer may read. Its evidence may have changed since.
        $closable = $lesson !== null && $lesson->isPublishedBy($model) ? $lesson : null;
        $ending = $closable === null ? null : $this->lessonEndings->ended($closable, $perimeter);
        $person = $request->user();
        if (($model?->status !== ProposalStatusEnum::Open || $model->action !== ProposalActionEnum::Create)
            && (! $isLessonSuspended || $ending !== null || ! $stored->expires_at->isFuture())) {
            unset($review['review_hash']);
        }

        if ($review !== null) {
            $review['product_name'] = Product::query()->whereKey($review['scope']['product_id'])->value('name');
        }
        if ($review !== null && $review['evidence'] !== null) {
            $review['evidence'] = array_map(fn (array $record): array => [
                'title' => $record['title'],
                'href' => route('explorer.show', ['item' => $record['item_id']], absolute: false),
            ], $review['evidence']);
        }
        $canDecide = $perimeter->role !== RoleEnum::Guest && $row['status'] === ProposalStatusEnum::Open->value
            && $hasReview && (! $isLesson || ($canReviewLesson && ($isLessonHidden ? $isDiscardOnly : ($lesson !== null || $model->action === ProposalActionEnum::Delete))));
        $lessonGroup = $canReviewLesson && ! $isLessonHidden && ! $isLessonEvidenceUnavailable && $model->action === ProposalActionEnum::Create
            ? $this->lessonGroup($request, $perimeter, $model, $lesson, $canDecide)
            : null;

        $isLessonWithheld = $isLessonEvidenceUnavailable && $lesson?->evidence !== null;
        if ($isLessonHidden || $isLessonWithheld) {
            // Who proposed a lesson can hint at the text this reviewer may not see.
            $row['proposed_by'] = [...$row['proposed_by'], 'name' => null, 'key_name' => null];
        }

        $diff = $model === null || $isLesson || $model->batch_id !== null ? null : $this->diffs->forProposal($model, $perimeter);
        $scan = app(ProposalTextScanService::class);
        $summary = $model?->status !== ProposalStatusEnum::Open || $isLesson ? null
            : $this->summaries->describe($perimeter, collect([$model]))[$model->id] ?? null;

        return Inertia::render('brain/proposals/show', [
            'proposal' => $row,
            'summary' => $summary,
            'diff' => $diff === null ? null : [
                ...$diff,
                'current' => $diff['current'] === null ? null : $scan->visible($diff['current']),
                'proposed' => $diff['proposed'] === null ? null : $scan->visible($diff['proposed']),
                'lines' => $this->diffs->visibleLines($diff['lines']),
            ],
            'lesson' => $isLessonWithheld ? null : $review,
            'isLessonEvidenceUnavailable' => $isLessonEvidenceUnavailable,
            'lessonRecallStatus' => $lessonRecallStatus,
            'isLessonSuspended' => $isLessonSuspended,
            'lessonRemoval' => $removalTarget === null ? null : [
                'source_id' => $removalTarget->source_id,
                'base_content_hash' => $removalTarget->content_hash,
                'base_revision_id' => $removable->native_revision_id,
            ],
            'lessonGroup' => $lessonGroup,
            'lessonEnding' => $ending,
            'lessonHistory' => $closable === null ? null : $this->lessonCases->history($closable),
            'lessonEndingOptions' => $closable !== null && $ending === null && $person instanceof User && $this->lessonEndings->isEnabled($closable)
                ? $this->lessonEndings->options($closable, $model, $perimeter, $person)
                : null,
            'canDecide' => $canDecide,
            'lessonApprovalBlock' => $canDecide && $lesson !== null && $model->action === ProposalActionEnum::Create && $person instanceof User
                ? $this->lessonApprovalBlock($perimeter, $model, $person) : null,
            'proposerRefusal' => $canDecide && $isNative ? $this->proposerRefusal($model) : null,
            'isLessonHidden' => $isLessonHidden,
            'retryAttempt' => $retryAttempt,
        ]);
    }

    /**
     * The key behind the proposal can no longer vouch for it, so it can only be rejected.
     *
     * @return array{block: string, key: array{name: string, since: string|null}|null}|null
     */
    private function proposerRefusal(Proposal $proposal): ?array
    {
        $refusal = app(ProposerKeyService::class)->refusals(collect([$proposal]))[$proposal->id] ?? null;

        return $refusal === null ? null : [
            'block' => $refusal['block']->value,
            'key' => $refusal['key_name'] === null ? null : ['name' => app(ProposalTextScanService::class)->visible($refusal['key_name']), 'since' => $refusal['since']],
        ];
    }

    /** Told before the person tries: someone else has to approve, or the lesson expired. */
    private function lessonApprovalBlock(PerimeterData $perimeter, Proposal $proposal, User $person): ?string
    {
        $entries = collect([$proposal]);

        return $this->lessonDecisions->blocks($perimeter, $person, $entries, $this->lessonDecisions->drafts($perimeter, $entries))[$proposal->id]->value ?? null;
    }

    /**
     * Similar drafts to read together. They carry no review hash, so none is approved from here.
     *
     * @return array{signal: string|null, occurrence_count: int, similar: list<array<string, mixed>>, published: list<array{id: string, situation: string, takeaway: string}>}
     */
    private function lessonGroup(Request $request, PerimeterData $perimeter, Proposal $proposal, ?AgentLesson $lesson, bool $canDecide): array
    {
        $decidedGroup = $request->session()->get(self::SIMILAR_LESSONS);
        $similarIds = [];
        if (! $canDecide && is_array($decidedGroup) && ($decidedGroup['proposal_id'] ?? null) === $proposal->id) {
            /** @var list<string> $similarIds */
            $similarIds = $decidedGroup['similar_ids'];
            $request->session()->forget(self::SIMILAR_LESSONS);
        }

        $similar = array_values(array_filter(
            $canDecide ? $this->lessonGroups->groupOf($perimeter, $proposal->id) : $this->lessonGroups->drafts($perimeter, $similarIds)->all(),
            static fn (AgentLesson $draft): bool => $draft->proposal_id !== $proposal->id,
        ));
        if ($canDecide) {
            $this->lessonTimer->start($request->session(), $proposal->id, $similar !== []);
        }

        $similarReviews = [];
        foreach ($similar as $draft) {
            $review = app(AgentLessonService::class)->review($draft, $perimeter);
            if ($draft->evidence === null || $review['evidence'] !== null) {
                $similarReviews[] = [
                    'proposal_id' => $draft->proposal_id,
                    ...Arr::except($review, ['review_hash', 'evidence']),
                ];
            }
        }

        return [
            'signal' => $lesson?->draft_signal?->value,
            'occurrence_count' => $this->lessonGroups->occurrenceCount($perimeter, $lesson === null ? $similar : [$lesson, ...$similar]),
            'similar' => $similarReviews,
            'published' => $canDecide && $lesson?->draft_signal !== null && $this->lessonEndings->isEnabled($lesson)
                ? array_map(static fn (AgentLesson $published): array => $published->only(['id', 'situation', 'takeaway']), $this->lessonGroups->publishedLike($perimeter, $lesson))
                : [],
        ];
    }

    /**
     * A person proposes a change from the reading view or the tree. Like every surface it only
     * submits a proposal; refusals (stale version, guest, duplicate) come back as form errors.
     */
    public function store(StoreBrainProposalRequest $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $perimeter = $this->sessions->requirePerimeter($request);
        $shownScopeId = $request->validated('scope_id');
        if (is_string($shownScopeId) && $shownScopeId !== $perimeter->scopeId) {
            return back()->withErrors(['body' => __('You switched to another client or product in another tab. Copy your text, reload the page and save again.')]);
        }

        try {
            $proposal = $this->propose->execute(
                $perimeter,
                null,
                ProposeBrainChangeData::fromInput($request->validated()),
                'web',
                $user,
            );
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['body' => $exception->getMessage()]);
        }

        $this->closeAnsweredGap($request, $proposal, $user);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $proposal->materialisation_status === ProposalMaterialisationStatusEnum::Applied
                ? __('Native change published.')
                : __('Proposal opened.'),
        ]);

        return redirect()->route('review.proposals.show', $proposal);
    }

    public function update(UpdateBrainProposalStatusRequest $request, string $proposal): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $perimeter = $this->lessonScope->forPage($this->sessions->requirePerimeter($request), $proposal);

        $model = $this->proposals->findInPerimeter($perimeter, $proposal);
        if ($model === null) {
            abort(404);
        }

        $isLessonDraft = $model->action === ProposalActionEnum::Create && AgentLessonService::isReservedPath($model->path);
        $similarIds = $isLessonDraft
            ? array_values(array_diff(array_column($this->lessonGroups->groupOf($perimeter, $model->id), 'proposal_id'), [$model->id]))
            : [];

        try {
            $this->updateStatus->execute(
                $perimeter,
                $model,
                new UpdateProposalStatusData(
                    status: ProposalStatusEnum::from($request->validated('status')),
                    note: $request->validated('note'),
                    lessonReviewHash: $request->validated('lesson_review_hash'),
                    isLessonRemovingCheck: $request->has('is_lesson_removing_check') ? $request->boolean('is_lesson_removing_check') : null,
                    lessonReviewTime: $isLessonDraft ? $this->lessonTimer->measure($request->session(), $model->id, $similarIds) : null,
                    repeatedLessonId: $request->validated('repeated_lesson_id'),
                ),
                $user,
            );
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['status' => $exception->getMessage()]);
        }

        if ($isLessonDraft) {
            $this->lessonTimer->finish($request->session(), $model->id);
            // The decided page may need a fresh confirmation before it can show the related drafts.
            $request->session()->put(self::SIMILAR_LESSONS, ['proposal_id' => $model->id, 'similar_ids' => $similarIds]);
        }

        return redirect()
            ->route('review.proposals.show', $proposal)
            ->with('success', true);
    }

    /** Retries the failed attempt requested by a signed-in reviewer in the proposal's perimeter. */
    public function retry(RetryBrainProposalRequest $request, string $proposal, RetryProposalMaterialisationAction $retry): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $perimeter = $this->lessonScope->forPage($this->sessions->requirePerimeter($request), $proposal);
        $model = $this->proposals->findInPerimeter($perimeter, $proposal);
        abort_if($model === null, 404);

        $retry->execute($perimeter, $model, $user, $request->failedAttempt());

        return to_route('review.proposals.show', $proposal);
    }

    /**
     * A proposal opened from the Gaps page converts the report it answers (#229), when the
     * person is an owner of the scope and the report is still open.
     */
    private function closeAnsweredGap(StoreBrainProposalRequest $request, Proposal $proposal, User $user): void
    {
        $gapReportId = $request->validated('gap_report_id');
        $perimeter = $this->sessions->requirePerimeter($request);

        if (! is_string($gapReportId) || $perimeter->role !== RoleEnum::Owner) {
            return;
        }

        $gapReport = $this->gapReports->findInPerimeter($perimeter, $gapReportId);

        if ($gapReport?->status === GapReportStatusEnum::Open) {
            $this->decideGap->execute($gapReport, $user, $proposal);
        }
    }
}
