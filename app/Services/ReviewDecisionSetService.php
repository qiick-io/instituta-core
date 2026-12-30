<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\PrepareReviewDecisionsAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\McpReviewActorData;
use App\Data\ReviewDecisionData;
use App\Enums\AdminChangeKindEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\ProposalRiskEnum;
use App\Enums\ReviewBlockEnum;
use App\Enums\ReviewDecisionEnum;
use App\Enums\ReviewDecisionPurposeEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Models\ApiKey;
use App\Models\GapReport;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\ReviewDecisionEntry;
use App\Models\ReviewDecisionSet;
use App\Models\User;
use App\Services\Mcp\McpActingCredentialService;
use App\Services\Mcp\McpGapReviewService;
use App\Services\Mcp\McpReviewAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Reads a decision set as the person who must confirm it sees it now (#784): every entry is
 * described again from the live records and compared with what was prepared.
 *
 * @phpstan-import-type Summary from ProposalSummaryService
 * @phpstan-import-type LessonDraft from AgentLessonDecisionService
 *
 * @phpstan-type Candidate array{id: string, digest: string, block: ReviewBlockEnum|null, risk: string|null, documents: int, paths: list<string>}
 * @phpstan-type Described array{summary: Summary|null, files: list<array{path: string, is_comparable: bool, lines: list<array{type: 'same'|'added'|'removed', text: string}>}>, lesson: LessonDraft|null, candidate: Candidate, product_name: string|null}
 * @phpstan-type LiveEntry array{entry: ReviewDecisionEntry, lesson: LessonDraft|null, summary: Summary|null, files: list<array{path: string, is_comparable: bool, lines: list<array{type: 'same'|'added'|'removed', text: string}>}>, gap: GapReport|null, change: array<string, mixed>|null, block: ReviewBlockEnum|null, product_name: string|null}
 */
final readonly class ReviewDecisionSetService
{
    public const int MAX_WAITING_SETS = 3;

    /** Reasons by proposal ID, for the page that opens after a person selected rows. */
    public const string LEFT_OUT_SESSION_KEY = 'review_left_out';

    public const string GAP_LEFT_OUT_SESSION_KEY = 'review_gaps_left_out';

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
        private AdminChangeService $changes,
        private AgentLessonDecisionService $lessons,
        private ProposerKeyService $proposers,
    ) {}

    /**
     * One limit for each person across all their keys, the browser and both purposes, so rotating keys does not raise it.
     * Call it after the organisation is locked.
     *
     * @throws ContractException
     */
    public static function assertBelowLimit(string $organisationId, int $userId): void
    {
        // A locking read counts the set another key stored while this call waited for the organisation.
        $waiting = ReviewDecisionSet::query()->useWritePdo()->where('organisation_id', $organisationId)->where('user_id', $userId)
            ->whereIn('state', [ReviewDecisionSetStateEnum::Preparing, ReviewDecisionSetStateEnum::Waiting])->where('expires_at', '>', now())->orderBy('expires_at')->lockForUpdate()->get(['id', 'expires_at']);
        $first = $waiting->first();

        if ($first !== null && $waiting->count() >= self::MAX_WAITING_SETS) {
            throw new ContractException(ContractErrorCodeEnum::RateLimited, 'Too many decision sets wait for confirmation. Confirm one or retry in '.max(1, (int) ceil(now()->diffInSeconds($first->expires_at))).' seconds.');
        }
    }

    /** The stored report, not the part of it that one reader sees. */
    public static function gapDigest(GapReport $gapReport): string
    {
        $parts = [self::GAP_DIGEST_VERSION, ...array_map(
            static fn (string $column): string => (string) $gapReport->getRawOriginal($column), ['id', 'kind', 'summary', 'question', 'related'],
        )];
        if ($gapReport->resolution_source_id !== null) {
            $parts[] = $gapReport->resolution_source_id;
            $parts[] = $gapReport->resolution['pr_url'] ?? null;
        }

        return hash('sha256', serialize($parts));
    }

    /**
     * The same owner-visible reports are eligible at preparation and during apply.
     *
     * @param  list<string>  $gapIds
     * @return Collection<string, GapReport>
     */
    public function openGaps(PerimeterData $perimeter, array $gapIds): Collection
    {
        return $gapIds === [] || $perimeter->role !== RoleEnum::Owner ? collect()
            : $this->gapReports->findManyInPerimeter($perimeter, $gapIds)->where('status', GapReportStatusEnum::Open)->keyBy('id');
    }

    /**
     * Call it as the person. An entry without a block can be confirmed as prepared.
     *
     * @param  list<string>|null  $entryIds
     * @return list<LiveEntry>
     */
    public function live(ReviewDecisionSet $set, PerimeterData $perimeter, User $person, ?array $entryIds = null): array
    {
        if ($set->purpose === ReviewDecisionPurposeEnum::Admin) {
            return $this->liveChanges($set, $person);
        }

        $entries = $set->entries()->when($entryIds !== null, static fn (Builder $entries) => $entries->whereKey($entryIds))->get();
        $described = $this->describe($perimeter, $person, array_values($entries->pluck('proposal_id')->filter()->all()));
        $gapIds = array_values($entries->pluck('gap_report_id')->filter()->all());
        $gaps = $this->openGaps($perimeter, $gapIds);

        return array_map(function (ReviewDecisionEntry $entry) use ($set, $described, $gaps): array {
            $proposal = $described[$entry->proposal_id ?? ''] ?? null;
            $gap = $gaps->get($entry->gap_report_id ?? '');
            $digest = $proposal['candidate']['digest'] ?? ($gap === null ? null : self::gapDigest($gap));
            $block = $proposal['candidate']['block'] ?? null;

            return [
                'entry' => $entry,
                'summary' => $proposal['summary'] ?? null,
                'files' => $proposal['files'] ?? [],
                'lesson' => $proposal['lesson'] ?? null,
                'gap' => $gap,
                'change' => null,
                'product_name' => $proposal['product_name'] ?? null,
                'block' => match (true) {
                    $digest === null || ! hash_equals($entry->digest, $digest) => ReviewBlockEnum::Changed,
                    $block !== null && ! self::isRejectableDespite($block, $entry->decision) => $block,
                    // The person can see a competing change that the key could not.
                    ($proposal['summary']['risk'] ?? null) === ProposalRiskEnum::High->value && $set->entries_count > 1 => ReviewBlockEnum::HighRiskAlone,
                    default => null,
                },
            ];
        }, array_values($entries->all()));
    }

    /** @return list<LiveEntry> */
    private function liveChanges(ReviewDecisionSet $set, User $person): array
    {
        return array_values($set->entries()->get()->map(function (ReviewDecisionEntry $entry) use ($set, $person): array {
            $described = $entry->kind === null || $entry->payload === null ? null
                : $this->changes->describe($set->organisation_id, $person, $entry->kind, $entry->payload);

            return [
                'entry' => $entry,
                'summary' => null,
                'files' => [],
                'lesson' => null,
                'gap' => null,
                'change' => $described['change'] ?? null,
                'product_name' => null,
                'block' => match (true) {
                    $described === null || ! hash_equals($entry->digest, $described['digest']) => ReviewBlockEnum::Changed,
                    $described['block'] === null && $described['is_high_impact'] && $set->entries_count > 1 => ReviewBlockEnum::HighRiskAlone,
                    default => $described['block'],
                },
            ];
        })->all());
    }

    /** An expired entry, one whose proposer lost access, or a lesson from the person's own key, cannot be approved here but can still be rejected. */
    public static function isRejectableDespite(ReviewBlockEnum $block, ReviewDecisionEnum $decision): bool
    {
        return $decision === ReviewDecisionEnum::Reject && (in_array($block, [ReviewBlockEnum::Expired, ReviewBlockEnum::LessonIssuer], true) || $block->isProposerGone());
    }

    /**
     * Open proposals and lesson drafts as the person sees them, whatever prepared the set. What they
     * cannot see completely is left out. Call it as the person.
     *
     * @param  list<string>  $proposalIds
     * @return array<string, Described>
     */
    private function describe(PerimeterData $perimeter, User $person, array $proposalIds): array
    {
        [$lessons, $proposals] = Proposal::query()->reviewableIn($perimeter, $proposalIds)->open()->reviewEntries()
            ->with(['source', 'apiKey', 'proposedByPrincipal'])->get()->toBase()
            ->partition(static fn (Proposal $proposal): bool => AgentLessonService::isReservedPath($proposal->path))
            ->map->values()->all();
        $summaries = $this->summaries->withLines($perimeter, $proposals);
        $blocks = $this->eligibility->blocks($perimeter, $person, $proposals);
        $drafts = $this->lessons->drafts($perimeter, $lessons);
        $lessonBlocks = $this->lessons->blocks($perimeter, $person, $lessons, $drafts);
        $productIds = $proposals->pluck('product_id')->filter()->unique()->all();
        $productNames = $productIds === [] ? collect() : Product::query()->whereKey($productIds)->pluck('name', 'id');

        $described = [];
        foreach ($proposals as $proposal) {
            $summary = $summaries[$proposal->id] ?? null;
            if ($summary !== null) {
                $product = $productNames->get($proposal->product_id ?? '');
                $described[$proposal->id] = [...$summary, 'lesson' => null, 'product_name' => is_string($product) ? $this->scan->visible($product) : null,
                    'candidate' => self::candidate($proposal, $summary['summary'], ProposalSummaryService::blockIncomplete($blocks[$proposal->id] ?? null, $summary['files']))];
            }
        }
        foreach ($lessons as $proposal) {
            $draft = $drafts[$proposal->id] ?? null;
            if ($draft !== null) {
                $described[$proposal->id] = ['summary' => null, 'files' => [], 'lesson' => $draft, 'product_name' => $draft['text']['product_name'], 'candidate' => self::lessonCandidate($proposal, $draft, $lessonBlocks[$proposal->id] ?? null)];
            }
        }

        return $described;
    }

    /**
     * What decides whether proposals can share a set, by proposal ID. Call it as the person.
     *
     * @param  list<string>  $proposalIds
     * @return array<string, Candidate>
     */
    public function candidates(PerimeterData $perimeter, User $person, array $proposalIds): array
    {
        return array_map(static fn (array $described): array => $described['candidate'], $this->describe($perimeter, $person, $proposalIds));
    }

    /**
     * Why these proposals are no candidates. Call it as the person.
     *
     * @param  list<string>  $proposalIds
     * @return array<string, string>
     */
    public function missingReasons(PerimeterData $perimeter, array $proposalIds): array
    {
        if ($proposalIds === []) {
            return [];
        }

        [$lessons, $proposals] = Proposal::query()->reviewableIn($perimeter, $proposalIds)->open()->reviewEntries()->get()->toBase()
            ->partition(static fn (Proposal $proposal): bool => AgentLessonService::isReservedPath($proposal->path))->all();

        return [
            ...array_fill_keys($proposalIds, ReviewBlockEnum::Changed->value),
            ...array_fill_keys($proposals->pluck('id')->all(), ReviewBlockEnum::ChangeUnavailable->value),
            ...array_map(static fn (ReviewBlockEnum $reason): string => $reason->value, $this->lessons->undecidableReasons($lessons->values())),
        ];
    }

    /**
     * Names what a selection left out, as this person may see it now. One they can no longer see keeps only its reason.
     *
     * @param  array<string, string>  $reasons  By proposal or gap ID.
     * @return list<array{id: string, title: string|null, product_name: string|null, created_at: string|null, is_visible: bool, reason: string, is_gap?: true}>
     */
    public function leftOut(PerimeterData $perimeter, array $reasons, bool $isGap = false): array
    {
        if ($reasons === []) {
            return [];
        }

        if ($isGap) {
            $gaps = $perimeter->role === RoleEnum::Owner ? $this->gapReports->findManyInPerimeter($perimeter, array_keys($reasons))->keyBy('id') : collect();

            return array_map(fn (string $id, string $reason): array => [
                'id' => $id,
                'title' => $gaps->has($id) ? $this->scan->visible($gaps->get($id)->summary) : null,
                'product_name' => null,
                'created_at' => $gaps->get($id)?->created_at?->toIso8601String(),
                'is_visible' => $gaps->has($id),
                'reason' => $reason,
                'is_gap' => true,
            ], array_keys($reasons), array_values($reasons));
        }

        $proposals = Proposal::query()->reviewableIn($perimeter, array_keys($reasons))->get()->keyBy('id');
        $labels = $this->lessons->labels($perimeter, array_values($proposals
            ->filter(static fn (Proposal $proposal): bool => AgentLessonService::isReservedPath($proposal->path))->pluck('id')->all()));

        return array_map(function (string $id, string $reason) use ($proposals, $labels): array {
            $proposal = $proposals->get($id);

            return [
                'id' => $id,
                // Every lesson has the same stored title, so one with hidden text has none.
                'title' => isset($labels[$id]) ? $labels[$id]['takeaway'] : ($proposal === null ? null : $this->scan->visible($proposal->title)),
                'product_name' => $labels[$id]['product_name'] ?? null,
                'created_at' => $proposal?->created_at?->toIso8601String(),
                'is_visible' => $proposal !== null,
                'reason' => $reason,
            ];
        }, array_keys($reasons), array_values($reasons));
    }

    /**
     * @param  Summary  $summary
     * @return Candidate
     */
    public static function candidate(Proposal $entry, array $summary, ?ReviewBlockEnum $block): array
    {
        return [
            'id' => $entry->id, 'digest' => $summary['digest'], 'block' => $block, 'risk' => $summary['risk'],
            'documents' => max(1, count($summary['documents'])),
            'paths' => array_map(static fn (string $path): string => $entry->source_id.'|'.$path, [$summary['path'], ...array_column($summary['documents'], 'path')]),
        ];
    }

    /**
     * A lesson has no risk level: the person sees what agents would receive from each one and answers for it.
     *
     * @param  LessonDraft  $draft
     * @return Candidate
     */
    public static function lessonCandidate(Proposal $entry, array $draft, ?ReviewBlockEnum $block): array
    {
        return ['id' => $entry->id, 'digest' => hash('sha256', $draft['digest'].'|'.($block->value ?? 'eligible')), 'block' => $block, 'risk' => null, 'documents' => 0, 'paths' => []];
    }

    /**
     * The entries that cannot be in this set, with the reason.
     *
     * @param  list<ReviewDecisionData>  $decisions
     * @param  array<string, Candidate>  $candidates
     * @return list<array{proposal_id: string|null, gap_id: string|null, reason: string}>
     */
    public static function refusals(array $decisions, array $candidates): array
    {
        $refused = [];
        $documents = 0;
        $approvedPaths = [];

        foreach ($decisions as $decision) {
            $candidate = $candidates[$decision->proposalId ?? ''] ?? null;
            $total = $documents + ($decision->gapId === null ? ($candidate['documents'] ?? 1) : 0);
            $paths = [];
            $reason = $total > PrepareReviewDecisionsAction::MAX_DOCUMENTS ? ReviewBlockEnum::TooManyDocuments : null;

            if ($candidate !== null) {
                $paths = $decision->decision === ReviewDecisionEnum::Approve ? $candidate['paths'] : [];
                $reason = match (true) {
                    $candidate['block'] !== null && ! self::isRejectableDespite($candidate['block'], $decision->decision) => $candidate['block'],
                    $candidate['risk'] === ProposalRiskEnum::High->value && count($decisions) > 1 => ReviewBlockEnum::HighRiskAlone,
                    array_intersect($paths, $approvedPaths) !== [] => ReviewBlockEnum::ConflictingChange,
                    default => $reason,
                };
            }

            if ($reason !== null) {
                $refused[] = ['proposal_id' => $decision->proposalId, 'gap_id' => $decision->gapId, 'reason' => $reason->value];

                continue;
            }

            // Only what stays in the list counts against the entries after it.
            $documents = $total;
            $approvedPaths = [...$approvedPaths, ...$paths];
        }

        return $refused;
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
     * An agent works for an owner of the scope. In the browser a person needs what the proposal page
     * needs, and every entry is checked on its own. An admin change needs the whole organisation without
     * area or folder limits, as its tools do.
     */
    public static function canDecideIn(ReviewDecisionSet $set, PerimeterData $perimeter): bool
    {
        return match (true) {
            $set->purpose === ReviewDecisionPurposeEnum::Admin => $perimeter->role === RoleEnum::Owner && ! $perimeter->isLimited(),
            $set->is_prepared_in_browser && $perimeter->role === RoleEnum::Member => ! $set->entries()->whereNotNull('gap_report_id')->exists(),
            default => $perimeter->role === RoleEnum::Owner,
        };
    }

    /**
     * The confirmation page. Only its person reaches this.
     *
     * @return array<string, mixed>
     */
    public function page(ReviewDecisionSet $set, User $person): array
    {
        $perimeter = $this->credentials->perimeterOf($person, $set->organisation_id, $set->scope_type, $set->scope_id);
        $state = $set->currentState();
        $isWaiting = $state === ReviewDecisionSetStateEnum::Waiting;
        $hasAccess = $perimeter !== null && self::canDecideIn($set, $perimeter);
        $live = $isWaiting && $hasAccess ? $this->live($set, $perimeter, $person) : [];
        $key = $set->api_key_id === null ? null : $set->apiKey()->first();
        $isKeyActive = $this->isKeyActive($key);
        $wholeSetChecks = array_filter($live, static fn (array $candidate): bool => $candidate['entry']->gap_report_id === null);
        $problem = match (true) {
            ! $isWaiting => null,
            ! $hasAccess => 'access_lost',
            ! $set->is_prepared_in_browser && ! $isKeyActive => 'key_inactive',
            count($live) !== $set->entries_count || in_array(ReviewBlockEnum::Changed, array_column($wholeSetChecks, 'block'), true) => 'changed',
            // An entry whose proposer lost access fails alone, so the others can still be confirmed.
            array_any($wholeSetChecks, static fn (array $entry): bool => $entry['block'] !== null && ! $entry['block']->isProposerGone()) => 'blocked',
            default => null,
        };

        $recipients = [];
        $rows = $live !== [] ? array_map(function (array $candidate) use (&$recipients): array {
            $gap = $candidate['gap'];
            $recipient = null;
            if ($gap !== null && $candidate['entry']->decision === ReviewDecisionEnum::AnswerOnly) {
                $identity = implode(':', [$gap->reported_by_principal_id, $gap->api_key_id, $gap->scope_type->value, $gap->scope_id]);
                if (! array_key_exists($identity, $recipients)) {
                    $audience = app(GapReplyAudienceService::class)->recipient($gap);
                    $recipients[$identity] = $audience === null ? null : [
                        ...$audience,
                        'scope_label' => $this->sessions->labelForScope(ScopeTypeEnum::from($audience['scope_type']), $audience['scope_id']) ?? $audience['scope_type'],
                    ];
                }
                $recipient = $recipients[$identity];
            }

            return $this->liveRow($candidate, $recipient);
        }, $live) : ($state === ReviewDecisionSetStateEnum::Preparing ? [] : $this->storedRows($set, $hasAccess ? $perimeter : null));

        return [
            'id' => $set->id,
            'reference' => $set->reference(),
            'purpose' => $set->purpose->value,
            'is_prepared_in_browser' => $set->is_prepared_in_browser,
            'state' => $state->value,
            'scope' => $this->sessions->labelForScope($set->scope_type, $set->scope_id),
            'reviewer_name' => $this->scan->visible($person->name),
            'key_name' => $key === null ? null : $this->scan->visible($key->name),
            // Where the person can revoke what prepared the list, while it still works.
            'revoke_in' => match (true) {
                $set->is_prepared_in_browser || ! $isKeyActive => null,
                $key?->oauth_client_id !== null => 'connected_apps',
                default => 'api_keys',
            },
            'expires_at' => $set->expires_at->toIso8601String(),
            'problem' => $problem,
            'processed_count' => count(array_filter($rows, static fn (array $row): bool => $row['result'] !== null)),
            'entries_count' => $set->entries_count,
            'entries' => $this->withProposerRefusals($set, $hasAccess ? $perimeter : null, $rows),
        ];
    }

    /**
     * Which key stopped an entry and when. An entry refused before the reason was recorded gets the reason that applies now.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function withProposerRefusals(ReviewDecisionSet $set, ?PerimeterData $perimeter, array $rows): array
    {
        $blockedIds = array_column(array_filter($rows, static fn (array $row): bool => in_array($row['kind'], ['proposal', 'lesson'], true)
            && ((ReviewBlockEnum::tryFrom((string) ($row['block'] ?? $row['reason']))?->isProposerGone() ?? false)
                || $row['reason'] === ContractErrorCodeEnum::Forbidden->value)), 'id');
        $proposalIds = $blockedIds === [] ? collect() : $set->entries()->whereKey($blockedIds)->whereNotNull('proposal_id')->pluck('proposal_id', 'id');
        $refusals = $perimeter === null || $proposalIds->isEmpty() ? []
            : $this->proposers->refusals(Proposal::query()->reviewableIn($perimeter, array_values($proposalIds->all()))->open()
                ->whereHas('source', static fn (Builder $source) => $source->where('provider', SourceProviderEnum::Native))->get()->toBase());

        return array_map(function (array $row) use ($proposalIds, $refusals): array {
            $refusal = $refusals[$proposalIds->get($row['id'])] ?? null;
            if ($refusal !== null && $row['reason'] === ContractErrorCodeEnum::Forbidden->value) {
                $row['reason'] = $refusal['block']->value;
            }
            $isShown = $refusal !== null && $refusal['key_name'] !== null && $refusal['block']->value === ($row['block'] ?? $row['reason']);

            return [...$row, 'proposer_key' => $isShown ? ['name' => $this->scan->visible($refusal['key_name']), 'since' => $refusal['since']] : null];
        }, $rows);
    }

    /**
     * @param  LiveEntry  $live
     * @param  array{scope_type: string, scope_id: string, visibility: string, role: string, scope_label: string}|null  $recipient
     * @return array<string, mixed>
     */
    private function liveRow(array $live, ?array $recipient): array
    {
        ['entry' => $entry, 'summary' => $summary, 'gap' => $gap, 'lesson' => $lesson] = $live;

        return [
            ...$this->row($entry),
            ...($lesson === null ? [] : ['kind' => 'lesson']),
            'lesson' => $lesson === null ? null : [
                ...$lesson['text'],
                'cases' => app(AgentLessonReviewCaseService::class)->forBrowser($lesson['cases']),
                'evidence' => array_map(static fn (array $record): array => [
                    'title' => $record['title'],
                    'href' => route('explorer.show', ['item' => $record['item_id']], absolute: false),
                ], $lesson['text']['evidence'])],
            'block' => $live['block']?->value,
            'product_name' => $live['product_name'],
            'summary' => $summary,
            'files' => $live['files'],
            'gap' => $gap === null ? null : [
                'kind' => $gap->kind->value,
                'summary' => $this->scan->visible($gap->summary),
                'question' => $gap->question === null ? null : $this->scan->visible($gap->question),
                'details' => $entry->payload,
                'recipient' => $recipient,
            ],
            'label' => $summary['path'] ?? null,
            'change' => $live['change'],
            // Counted for the page only: the number changes with every new entry.
            'purge' => $entry->kind === AdminChangeKindEnum::ShortenRetention && $live['block'] === null ? $this->changes->purgePreview($entry->payload ?? []) : null,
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
        $proposals = $perimeter === null ? collect() : Proposal::query()->reviewableIn($perimeter, array_values($entries->pluck('proposal_id')->filter()->all()))
            ->get(['id', 'path', 'product_id'])->keyBy('id');
        $productIds = $proposals->pluck('product_id')->filter()->unique()->all();
        $productNames = $productIds === [] ? collect() : Product::query()->whereKey($productIds)->pluck('name', 'id');
        $gapIds = array_values($entries->pluck('gap_report_id')->filter()->all());
        // A closed gap keeps its text, so the person can tell the dismissed reports from the ones left open.
        $gaps = $gapIds === [] || $perimeter?->role !== RoleEnum::Owner ? collect()
            : $this->gapReports->findManyInPerimeter($perimeter, $gapIds)->keyBy('id');

        return array_values($entries->map(function (ReviewDecisionEntry $entry) use ($proposals, $productNames, $gaps): array {
            $proposal = $proposals->get($entry->proposal_id ?? '');
            $path = $proposal?->path;
            $product = $productNames->get($proposal->product_id ?? '');
            $isLesson = is_string($path) && AgentLessonService::isReservedPath($path);
            $gap = $gaps->get($entry->gap_report_id ?? '');

            return [
                ...$this->row($entry), 'block' => null, 'lesson' => null, 'summary' => null, 'files' => [], 'gap' => null, 'change' => null, 'purge' => null,
                'product_name' => is_string($product) ? $this->scan->visible($product) : null,
                ...($isLesson ? ['kind' => 'lesson'] : []),
                'label' => match (true) {
                    $gap !== null => $this->scan->visible($gap->summary),
                    is_string($path) && ! $isLesson => $this->scan->visible($path),
                    default => null,
                },
            ];
        })->all());
    }

    /** @return array<string, mixed> */
    private function row(ReviewDecisionEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'position' => $entry->position + 1,
            'kind' => $entry->kind->value ?? ($entry->gap_report_id === null ? 'proposal' : 'gap'),
            'decision' => $entry->decision->value,
            'note' => $entry->note === null ? null : $this->scan->visible($entry->note),
            'is_marked_removing_check' => $entry->is_marked_removing_check === true,
            'result' => $entry->result?->value,
            'reason' => $entry->reason,
        ];
    }

    /**
     * What the agent reads after the person decided on admin changes: states and codes, never a name or address.
     *
     * @return array<string, mixed>
     */
    public function changeResult(ReviewDecisionSet $set): array
    {
        $entries = $set->entries()->get();

        return [
            ...$this->resultHead($set),
            'kind' => $entries->first()?->kind?->value,
            'entries' => array_values($entries->map(static fn (ReviewDecisionEntry $entry): array => [
                'index' => $entry->position,
                'result' => $entry->result?->value,
                'reason' => $entry->reason,
            ])->all()),
        ];
    }

    /** @return array<string, string|null> */
    private function resultHead(ReviewDecisionSet $set): array
    {
        return [
            'decision_set_id' => $set->id,
            'state' => $set->currentState()->value,
            'confirm_url' => route('review.decisions.show', $set),
            'expires_at' => $set->expires_at->toIso8601String(),
            'confirmed_at' => $set->confirmed_at?->toIso8601String(),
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
        $refused = $set->preparation_refusals ?? [];
        if ($set->state === ReviewDecisionSetStateEnum::Preparing) {
            $head = $this->resultHead($set);

            return [
                ...$head,
                ...($set->currentState() === ReviewDecisionSetStateEnum::Preparing ? ['review_url' => $head['confirm_url']] : []),
                'confirm_url' => null,
                'entries' => [],
                'refused' => $refused,
            ];
        }

        $entries = $set->entries()->get();
        $readable = array_fill_keys([
            ...$this->access->visibleEntryIds($actor, array_values($entries->pluck('proposal_id')->filter()->all())),
            ...$this->gaps->visibleIds($actor, array_values($entries->pluck('gap_report_id')->filter()->all()), isOpenOnly: false),
        ], true);
        $entries = $entries->filter(static fn (ReviewDecisionEntry $entry): bool => isset($readable[$entry->proposal_id ?? $entry->gap_report_id ?? '']));

        return $entries->isEmpty() && $refused === [] ? null : [
            ...$this->resultHead($set),
            ...($set->entries_count === 0 ? ['confirm_url' => null] : []),
            'refused' => $refused,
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
