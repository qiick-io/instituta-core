<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\EmbedAgentLessonAction;
use App\Actions\RecordAgentLessonDeliveryAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Data\SearchQueryData;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Brain\Support\TokenEstimator;
use App\Data\AgentLessonDeliveryData;
use App\Data\AgentLessonRecallData;
use App\Data\QueryEmbeddingData;
use App\Enums\AgentLessonEndingEnum;
use App\Enums\AgentLessonRecallReasonEnum;
use App\Enums\AgentLessonRecallStatusEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\VaultVersion;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Selects reviewed product lessons within the snapshot and claims deliveries after it closes. */
final readonly class AgentLessonRecallService
{
    private const int MAX_LESSONS = 3;

    private const int MAX_TOKENS = 450;

    private const int BUDGET_DIVISOR = 10;

    private const int MAX_CANDIDATES = 200;

    private const int MIN_MATCHED_TERMS = 2;

    private const int MIN_TAKEAWAY_MATCHED_TERMS = 3;

    private const int MAX_TRIGGER_TERMS = 24;

    private const int MAX_TASK_TERMS = 200;

    private const int MAX_EMBEDDING_TERMS = 32;

    private const float MIN_FOCUS_COVERAGE = 0.34;

    private const float MIN_TASK_COVERAGE = 0.30;

    private const float MIN_TAKEAWAY_COVERAGE = 0.50;

    private const float MIN_TAKEAWAY_TERM_SHARE = 0.30;

    private const float MIN_RELATIVE_STRENGTH = 0.75;

    /**
     * Focus phrases whose trailing word is generic task language. Only the listed distinctive
     * stems participate in matching, so unrelated focuses such as database lock stay abstained.
     *
     * @var array<string, list<string>>
     */
    private const array RELAXED_FOCUS_PHRASES = [
        'migration lock' => ['migration'],
        'phpstan error' => ['phpstan'],
    ];

    public const string CONFLICT_NEXT_STEP = 'Follow the governing rule: this lesson contradicts it and was not delivered. Report it with instituta_feedback kind contradiction, naming the lesson and the rule in related, so a person can review and retire it.';

    /** Stems that fit almost any task. They need company from words that name the subject. */
    private const array GENERIC_STEMS = [
        'add', 'after', 'against', 'agent', 'already', 'another', 'apply', 'because', 'before', 'branch', 'change', 'check', 'code',
        'confirm', 'cover', 'data', 'error', 'existing', 'fail', 'file', 'fix', 'head', 'instead',
        'issue', 'local', 'locally', 'make', 'new', 'old', 'one', 'only', 'package', 'pass', 'product', 'pull', 'push', 'request', 'review',
        'production', 'red', 'report', 'repository', 'result', 'reviewer', 'run', 'still', 'such', 'task', 'test', 'update', 'while', 'work', 'write',
    ];

    // Apply the same function-word filter to the task and situation, even in a mixed-language pack.
    private const array ADDITIONAL_STOP_WORDS = [
        // Italian
        'agli', 'al', 'alla', 'alle', 'allo', 'anche', 'che', 'chi', 'con', 'come', 'cui',
        'da', 'dagli', 'dai', 'dal', 'dalla', 'dalle', 'dallo', 'degli', 'dei', 'del', 'della', 'delle',
        'dello', 'di', 'dove', 'fra', 'già', 'gli', 'ha', 'il', 'la', 'le', 'lo', 'nel', 'nella', 'nelle',
        'nello', 'non', 'per', 'più', 'quale', 'quando', 'quindi', 'se', 'senza', 'si', 'sono', 'stata', 'stato', 'su',
        'tra', 'un', 'una', 'uno',
        // German
        'aber', 'alle', 'als', 'am', 'an', 'auch', 'auf', 'aus', 'bei', 'beim', 'bin', 'bis', 'da', 'dabei',
        'damit', 'dann', 'das', 'dass', 'dem', 'den', 'der', 'des', 'die', 'dies', 'diese', 'dieser', 'doch', 'dort',
        'du', 'ein', 'eine', 'einem', 'einen', 'einer', 'eines', 'er', 'es', 'etwas', 'für', 'gegen', 'hat',
        'haben', 'hier', 'ich', 'ihm', 'ihn', 'ihr', 'im', 'immer', 'ins', 'ist', 'kann', 'kein', 'keine', 'man', 'mit', 'müssen',
        'nach', 'nicht', 'noch', 'nur', 'ob', 'oder', 'ohne', 'schon', 'sein', 'seine', 'sich', 'sie', 'sind', 'so', 'über',
        'um', 'und', 'uns', 'unter', 'vom', 'von', 'vor', 'war', 'was', 'weil', 'wenn', 'wer', 'werden', 'wie', 'wir',
        'wird', 'wurde', 'zu', 'zum', 'zur',
        // French and Spanish
        'afin', 'alors', 'au', 'aux', 'avec', 'ce', 'ces', 'cette', 'dans', 'de', 'des', 'du', 'en', 'est',
        'et', 'les', 'leur', 'nous', 'où', 'par', 'pas', 'pour', 'quand', 'que', 'qui', 'sans', 'ses', 'sur',
        'une', 'vous', 'al', 'como', 'cuando', 'del', 'desde', 'donde', 'el', 'entre', 'esta', 'este', 'las',
        'los', 'más', 'nos', 'para', 'pero', 'por', 'sin', 'sus', 'también', 'una', 'uno',
    ];

    public function __construct(
        private AgentLessonService $lessons,
        private BrainPerimeterQueryService $perimeters,
        private RecordAgentLessonDeliveryAction $deliveries,
        private PerimeterScopeColumnsService $scopes,
        private BrainEmbeddingService $embeddings,
    ) {}

    /** Prepare the minimal provider input for a live lesson-only opening after checking scope and opt-in. */
    public function lessonQuery(PerimeterData $perimeter, ApiKey $key, AgentLessonRecallData $recall, #[\SensitiveParameter] string $task): ?string
    {
        $activity = $key->metadata['lesson_activity_type'] ?? $recall->activity;
        if ($perimeter->scopeType !== ScopeTypeEnum::Product || $perimeter->credentialId !== $key->id || $key->organisation_id === null
            || $this->lessons->folderProblem($perimeter) !== null || ! $this->scopes->coversProduct($key->scope_type, $key->scope_id, $perimeter->scopeId)
            || ($recall->activity !== null && $activity !== $recall->activity)
            || ! $this->lessons->isEnabled($key->organisation_id, $perimeter->scopeId, AgentLessonService::RECALL_ENABLED)) {
            return null;
        }

        $task = self::taskText($task);
        $terms = array_slice(array_filter(self::matchingTerms($task), static fn (string $term): bool => preg_match('/\A\p{L}{2,32}\z/u', $term) === 1), 0, self::MAX_EMBEDDING_TERMS);
        if ($terms === [] || app(ProposalContentScreeningService::class)->shortTextRefusals(['query' => [$task]]) !== []) {
            return null;
        }

        $hasVectors = ItemSection::lessonVectorRows()->useWritePdo()
            ->where('item_sections.organisation_id', $key->organisation_id)->where('item_sections.product_id', $perimeter->scopeId)
            ->whereIn('item_sections.item_id', Item::query()->withinPerimeter($perimeter)->select('items.id'))
            ->join('agent_lessons', 'agent_lessons.id', '=', 'item_sections.agent_lesson_id')
            ->whereColumn('agent_lessons.native_revision_id', 'item_sections.lesson_revision_id')
            ->whereNull('agent_lessons.suspended_at')->whereNotNull('agent_lessons.approval_fingerprint')->where('agent_lessons.expires_at', '>', now('UTC'))
            ->when($activity !== null, static fn ($query) => $query->where('agent_lessons.activity_type', $activity))
            ->whereHas('embeddings.modelVersion', fn ($query) => $query->where($this->embeddings->configuredModel()))->exists();

        return $hasVectors ? 'Task keywords: '.implode(' ', $terms) : null;
    }

    /**
     * The caller has validated any existing session and opens a consistent read when a vault is available.
     * Confirm a snapshot's empty publication reason against live access before returning it.
     *
     * @param  array<string, mixed>  $pack
     * @param  (Closure(): list<array{item: string, statement: string, citation: array<string, mixed>}>)|null  $governing  The governing rules and decisions a lesson cannot override.
     * @param  list<array<string, mixed>>  $conflicts  Receives the matching lessons that contradict one of them.
     * @param  list<AgentLesson>|null  $indexCandidates  When requested, receives candidates before the lexical threshold.
     * @return non-empty-list<AgentLessonDeliveryData>|AgentLessonRecallReasonEnum The matches, or why there are none.
     */
    public function select(array $pack, PerimeterData $perimeter, ApiKey $key, AgentLessonRecallData $recall, ?VaultVersion $vault, ?string $area, ?string $session, int $remaining, ?Closure $governing = null, array &$conflicts = [], ?QueryEmbeddingData $embedding = null, ?array &$indexCandidates = null): array|AgentLessonRecallReasonEnum
    {
        if ($perimeter->scopeType !== ScopeTypeEnum::Product) {
            return AgentLessonRecallReasonEnum::ProductRequired;
        }

        $productId = $perimeter->scopeId;
        $organisationId = $key->organisation_id;
        $boundActivity = $key->metadata['lesson_activity_type'] ?? null;
        if ($perimeter->credentialId !== $key->id || $this->lessons->folderProblem($perimeter) !== null
            || ! $this->scopes->coversProduct($key->scope_type, $key->scope_id, $productId)
            || ($pack['product_id'] ?? $productId) !== $productId || $organisationId === null || ($vault !== null && $vault->organisation_id !== $organisationId)
            || ($boundActivity !== null && $recall->activity !== null && $boundActivity !== $recall->activity)) {
            return AgentLessonRecallReasonEnum::NotPermitted;
        }
        if (! $this->lessons->isEnabled($organisationId, $productId, AgentLessonService::RECALL_ENABLED)) {
            return AgentLessonRecallReasonEnum::RecallOff;
        }
        if ($vault === null) {
            return AgentLessonRecallReasonEnum::NoSnapshot;
        }

        /** @var string $task */
        $task = $pack['q'];
        $task = self::taskText($task);
        $published = AgentLesson::query()->useWritePdo()->where('organisation_id', $organisationId)->where('product_id', $productId)
            ->whereNotNull('approval_fingerprint')
            ->whereIn('native_revision_id', DB::table('vault_version_items')->where('vault_version_id', $vault->id)->select('item_revision_id'))
            ->selectRaw('1')->limit(1);
        $product = Product::query()->useWritePdo()->select(['name', 'slug'])->addSelect(['has_published_lesson' => $published])->find($productId);
        if ($product === null || ! $product->getAttribute('has_published_lesson')) {
            return $perimeter->isLimited() || $perimeter->maxVisibility !== VisibilityEnum::Restricted
                ? AgentLessonRecallReasonEnum::NoneMatched : AgentLessonRecallReasonEnum::NonePublished;
        }
        $ignored = self::stems($product->name.' '.$product->slug);
        $generic = array_map(self::stem(...), self::GENERIC_STEMS);
        $focusTerms = $recall->focus === null ? [] : self::focusTerms($recall->focus, $ignored, $generic);
        $focusWords = array_diff(self::stems($recall->focus ?? ''), $ignored);
        $taskTerms = array_slice(array_values(array_diff(self::stems($task), $ignored, $generic)), 0, self::MAX_TASK_TERMS);
        $hasLexicalInput = $recall->focus === null ? count($taskTerms) >= self::MIN_MATCHED_TERMS : $focusTerms !== [];
        $floor = $embedding !== null && $recall->focus === null ? EmbedAgentLessonAction::cosineFloor() : null;
        if (! $hasLexicalInput && $floor === null && $indexCandidates === null) {
            return AgentLessonRecallReasonEnum::NoneMatched;
        }

        $candidates = $this->candidatesFor($perimeter, $organisationId, $productId, $boundActivity ?? $recall->activity, $vault, $session);
        if ($candidates->isEmpty()) {
            if ($boundActivity === null && $recall->activity !== null && $area === null) {
                // A diagnostic is optional. Verify at most one different-activity witness through the live gate.
                $other = $this->candidates($organisationId, $productId, null, $vault, $session, otherActivity: $recall->activity)->first();
                if ($other !== null && $this->status($other, $perimeter) === AgentLessonRecallStatusEnum::Available) {
                    return AgentLessonRecallReasonEnum::ActivityFiltered;
                }
            }

            return AgentLessonRecallReasonEnum::NoneMatched;
        }

        $candidates = $this->lessons->readable($perimeter, $candidates);
        $itemIds = [];
        foreach ($candidates as $candidate) {
            if ($candidate->item_id !== null) {
                $itemIds[] = $candidate->item_id;
            }
        }
        if ($itemIds === []) {
            return AgentLessonRecallReasonEnum::NoneMatched;
        }

        $items = $this->perimeters->restrict(Item::query(), $perimeter, shouldUseRecordLookup: true, recordIds: $itemIds)
            ->whereIn('id', $itemIds)->where('organisation_id', $organisationId)->where('product_id', $productId)
            ->where('status', ItemStatusEnum::Active->value)->where('trust_level', TrustLevelEnum::Untrusted->value)
            ->when($area !== null, fn ($query) => $query->where('area', $area))
            ->get()->keyBy('id');

        $readableEvidence = $this->lessons->readableEvidence($perimeter, $candidates);
        $triggers = [];
        $reviewedHashes = [];
        foreach ($candidates as $lesson) {
            $item = $items->get($lesson->item_id);
            if ($item === null || ! isset($readableEvidence[$lesson->id]) || $item->source_id !== $lesson->source_id || $item->stable_key !== $lesson->id
                || $lesson->getAttribute('reviewed_key') !== $lesson->id
                || $item->path !== AgentLessonService::path($lesson->id)
                || (int) $item->getRawOriginal('revision_generation') !== (int) $lesson->getAttribute('reviewed_generation')) {
                continue;
            }

            $triggerWords = array_diff(self::stems($lesson->situation), $ignored);
            $trigger = array_slice(array_values(array_diff($triggerWords, $generic)), 0, self::MAX_TRIGGER_TERMS);
            $triggers[] = ['lesson' => $lesson, 'item' => $item, 'terms' => $trigger, 'words' => $triggerWords];
            if ($floor !== null && $lesson->native_revision_id !== null) {
                $reviewedHashes[$lesson->native_revision_id] = EmbedAgentLessonAction::payloadHash($lesson);
            }
        }

        if ($indexCandidates !== null) {
            $indexCandidates = array_column($triggers, 'lesson');
        }
        if (! $hasLexicalInput && $floor === null) {
            return AgentLessonRecallReasonEnum::NoneMatched;
        }

        $frequencies = array_count_values(array_merge(...array_column($triggers, 'terms')));
        $corpusSize = count($triggers);
        $weights = array_map(static fn (int $frequency): float => 1.0 + log(($corpusSize + 1) / ($frequency + 1)), $frequencies);
        /** @var list<array{statement: string}> $rules */
        $rules = $pack['rules'];
        $statements = array_column($rules, 'statement');
        $input = $recall->focus === null ? $taskTerms : $focusTerms;
        $inputWeight = self::termWeight($input, $weights);
        $threshold = $recall->focus === null ? self::MIN_TASK_COVERAGE : self::MIN_FOCUS_COVERAGE;
        $canMatchTakeaway = count($input) >= self::MIN_TAKEAWAY_MATCHED_TERMS;
        $semanticScores = $embedding === null || $floor === null ? [] : $this->embeddings->lessonScores($embedding, $reviewedHashes, $floor);
        $ranked = [];
        foreach ($triggers as ['lesson' => $lesson, 'item' => $item, 'terms' => $trigger, 'words' => $triggerWords]) {
            if ($this->isCoveredByRule($lesson->takeaway, $statements)) {
                continue;
            }

            // Lexical matches retain their precedence and strength gate. A cosine can fill an abstention.
            $cosine = $semanticScores[$lesson->native_revision_id] ?? null;
            if ($cosine !== null) {
                $ranked[$lesson->id] = ['lesson' => $lesson, 'item' => $item, 'score' => [$cosine, 0, 0.0, 0.0]];
            }

            $matched = array_intersect($trigger, $input);
            $matchedWeight = self::termWeight($matched, $weights);
            $triggerWeight = self::termWeight($trigger, $weights);
            $hasSingleFocusMatch = $recall->focus !== null && count($input) === 1 && $matched !== [];
            if (! $hasSingleFocusMatch && (count($matched) < self::MIN_MATCHED_TERMS || $matchedWeight < min($triggerWeight, $inputWeight) * $threshold)) {
                if (! $canMatchTakeaway) {
                    continue;
                }

                // Short overlaps can describe different actions. Require three distinct matches in the takeaway itself.
                $triggerWords = array_diff(self::stems($lesson->takeaway), $ignored);
                $trigger = array_slice(array_values(array_diff($triggerWords, $generic)), 0, self::MAX_TRIGGER_TERMS);
                $matched = array_intersect($trigger, $input);
                $matchedWeight = self::termWeight($matched, $weights);
                $triggerWeight = self::termWeight($trigger, $weights);
                if (count($matched) < self::MIN_TAKEAWAY_MATCHED_TERMS || count($matched) < count($trigger) * self::MIN_TAKEAWAY_TERM_SHARE
                    || $matchedWeight < min($triggerWeight, $inputWeight) * self::MIN_TAKEAWAY_COVERAGE) {
                    continue;
                }
            }
            // A broad task can break a tie between relevant focuses, but cannot supply a missing focus match.
            $focusContext = count(array_intersect($triggerWords, $focusWords, $generic));
            $specificity = $recall->focus !== null && count($focusTerms) > 1 ? $matchedWeight / $triggerWeight : 0.0;
            $taskWeight = self::termWeight(array_intersect($trigger, $taskTerms), $weights);
            $ranked[$lesson->id] = ['lesson' => $lesson, 'item' => $item, 'score' => [$matchedWeight, $focusContext, $specificity, $taskWeight]];
        }
        usort($ranked, static fn (array $left, array $right): int => ($right['score'] <=> $left['score']) ?: strcmp($left['lesson']->id, $right['lesson']->id));

        $safeIds = $this->lessons->safeRecallIds(array_column($ranked, 'lesson'));
        $selected = [];
        $hasMatch = false;
        $governingStatements = null;
        foreach ($ranked as ['lesson' => $lesson, 'item' => $item, 'score' => $score]) {
            if (! isset($safeIds[$lesson->id])) {
                continue;
            }

            // Governing guidance wins. A lesson that contradicts it goes back to a person instead of to the agent.
            $governingStatements ??= $governing === null ? [] : $governing();
            $rule = LessonRuleConflictService::contradictedRule($lesson->takeaway, $governingStatements);
            if ($rule !== null) {
                if (count($conflicts) < self::MAX_LESSONS) {
                    $conflicts[] = [
                        'lesson_id' => $lesson->id,
                        'citation' => ['path' => $item->path, 'section' => AgentLessonService::ANCHOR, 'revision_id' => $lesson->native_revision_id],
                        'rule' => ['item' => $rule['item'], 'citation' => $rule['citation']],
                        'next_step' => self::CONFLICT_NEXT_STEP,
                    ];
                }

                continue;
            }

            $evidence = [
                'lesson_id' => $lesson->id,
                'activity_type' => $lesson->activity_type,
                'outcome_kind' => $lesson->outcome_kind,
                'markdown' => '> '.preg_replace('/\R/u', "\n> ", $lesson->takeaway),
                'trust' => TrustLevelEnum::Untrusted->value,
                'authority' => 'evidence',
                'citation' => [
                    'path' => $item->path,
                    'section' => AgentLessonService::ANCHOR,
                    'revision_id' => $lesson->native_revision_id,
                ],
            ];
            $estimate = TokenEstimator::forText(json_encode(
                [...$evidence, 'token_estimate' => self::MAX_TOKENS],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ));
            if ($estimate <= $remaining) {
                $selected[] = new AgentLessonDeliveryData($lesson, [...$evidence, 'token_estimate' => $estimate], $score);
            } elseif (! $hasMatch) {
                // Never hint at a lesson that this credential could not receive with a larger budget.
                $hasMatch = $this->isStillEligible($lesson, $perimeter);
            }
        }

        if ($selected !== []) {
            return $selected;
        }

        return $hasMatch ? AgentLessonRecallReasonEnum::BudgetUsed : AgentLessonRecallReasonEnum::NoneMatched;
    }

    /**
     * @param  array<int, string>  $terms
     * @param  array<string, float>  $weights
     */
    private static function termWeight(array $terms, array $weights): float
    {
        return array_sum(array_map(static fn (string $term): float => $weights[$term] ?? 1.0, $terms));
    }

    /** A restricted view cannot use an empty match to infer that a hidden lesson exists. */
    public function canDiscloseEmptyPublication(PerimeterData $perimeter): bool
    {
        return $this->perimeters->allowsUnrestrictedScope($perimeter, BrainResourceRegistryService::READ);
    }

    /**
     * Count a lesson against the pack only once this request has recorded its delivery.
     *
     * @param  array<string, mixed>  $pack
     * @param  list<AgentLessonDeliveryData>  $selected
     */
    public function append(array &$pack, string $session, array $selected, PerimeterData $perimeter, int $remaining): void
    {
        /** @var int $tokensUsed */
        $tokensUsed = $pack['token_estimate'];
        $delivered = [];
        $submitters = [];
        $minimumStrength = null;
        while ($selected !== [] && count($delivered) < self::MAX_LESSONS) {
            $index = self::nextDelivery($selected, $submitters);
            $candidate = $selected[$index];
            unset($selected[$index]);
            if ($minimumStrength !== null && $candidate->score[0] < $minimumStrength) {
                break;
            }
            $submitter = $candidate->lesson->getAttribute('submitter');
            $estimate = $candidate->evidence['token_estimate'];
            if ($estimate > $remaining || ! $this->isStillEligible($candidate->lesson, $perimeter)) {
                continue;
            }
            $isClaimed = $this->deliveries->execute($candidate->lesson, $session, $perimeter);
            if ($isClaimed === null) {
                if ($delivered === []) {
                    $pack['lessons_reason'] = AgentLessonRecallReasonEnum::Unavailable->value;
                }
                break;
            }
            if (! $isClaimed) {
                continue;
            }

            $delivered[] = $candidate->evidence;
            // Compare weaker matches against a lesson the session could actually receive.
            $minimumStrength ??= $candidate->score[0] * self::MIN_RELATIVE_STRENGTH;
            $remaining -= $estimate;
            $tokensUsed += $estimate;
            // Keep each successful claim in the response even if a later candidate times out.
            $pack['token_estimate'] = $tokensUsed;
            $pack['lessons'] = $delivered;
            unset($pack['lessons_reason']);
            if ($submitter !== null) {
                $submitters[$submitter] = true;
            }
        }
    }

    /**
     * Prefer an unrepresented submitter within the highest remaining score.
     *
     * @param  non-empty-array<int, AgentLessonDeliveryData>  $selected
     * @param  array<string, true>  $submitters
     */
    private static function nextDelivery(array $selected, array $submitters): int
    {
        $first = array_key_first($selected);
        foreach ($selected as $index => $candidate) {
            if ($candidate->score !== $selected[$first]->score) {
                break;
            }
            $submitter = $candidate->lesson->getAttribute('submitter');
            if ($submitter === null || ! isset($submitters[$submitter])) {
                return $index;
            }
        }

        return $first;
    }

    /** A historical selection cannot authorize a delivery after the vault transaction closes. */
    public function isStillEligible(AgentLesson $selected, PerimeterData $perimeter): bool
    {
        $live = AgentLesson::query()->useWritePdo()->find($selected->id);

        return $live !== null && $live->approval_fingerprint === $selected->approval_fingerprint
            && $live->native_revision_id === $selected->native_revision_id
            && $this->status($live, $perimeter) === AgentLessonRecallStatusEnum::Available;
    }

    /** Explain the same live eligibility that the delivery path applies to a published lesson. */
    public function status(AgentLesson $lesson, PerimeterData $perimeter): AgentLessonRecallStatusEnum
    {
        $ending = $this->lessons->ending($lesson);
        if ($ending !== null && $this->lessons->endsFor($ending, $perimeter)) {
            return AgentLessonRecallStatusEnum::Ended;
        }
        if (! $lesson->expires_at->isFuture()) {
            return AgentLessonRecallStatusEnum::Expired;
        }
        if ($lesson->suspended_at !== null) {
            return AgentLessonRecallStatusEnum::Suspended;
        }
        if ($lesson->evidence === null) {
            return AgentLessonRecallStatusEnum::Legacy;
        }
        if (! $this->lessons->hasLiveApproval($lesson, $this->lessons->policyFingerprints($lesson, $ending?->reference_item_id))
            || ! $this->hasCurrentPublishedRevision($lesson, $perimeter) || ! $this->lessons->isSafeForRecall($lesson)) {
            return AgentLessonRecallStatusEnum::NeedsReview;
        }
        if (! $this->lessons->isReadable($perimeter, $lesson) || ! $this->lessons->hasReadableEvidence($lesson, $perimeter)) {
            return AgentLessonRecallStatusEnum::EvidenceUnavailable;
        }

        return $this->lessons->isEnabled($lesson->organisation_id, $lesson->product_id, AgentLessonService::RECALL_ENABLED)
            ? AgentLessonRecallStatusEnum::Available : AgentLessonRecallStatusEnum::Disabled;
    }

    private function hasCurrentPublishedRevision(AgentLesson $live, PerimeterData $perimeter): bool
    {
        return $this->withCurrentPublishedRevisions(collect([$live]), $perimeter)->isNotEmpty();
    }

    /**
     * Load the same publication, revision and perimeter proof for exact reads and index offers.
     *
     * @param  Collection<int, AgentLesson>  $lessons
     * @return Collection<int, AgentLesson>
     */
    private function withCurrentPublishedRevisions(Collection $lessons, PerimeterData $perimeter): Collection
    {
        $itemIds = array_values(array_unique(array_filter(
            $lessons->map(static fn (AgentLesson $lesson): ?string => $lesson->item_id)->all(),
            is_string(...),
        )));
        if ($itemIds === []) {
            return collect();
        }
        $items = $this->perimeters->restrict(Item::query(), $perimeter, shouldUseRecordLookup: true, recordIds: $itemIds)
            ->whereKey($itemIds)->where('status', ItemStatusEnum::Active->value)->where('trust_level', TrustLevelEnum::Untrusted->value)->get()->keyBy('id');
        $revisions = ItemRevision::query()->useWritePdo()->whereNull('withdrawn_at')
            ->whereKey($lessons->pluck('native_revision_id')->filter()->unique()->values()->all())->get()->keyBy('id');
        $proposals = Proposal::query()->useWritePdo()->whereKey($lessons->pluck('proposal_id')->unique()->values()->all())->get()->keyBy('id');
        $sources = Source::query()->useWritePdo()->whereKey($lessons->pluck('source_id')->unique()->values()->all())->whereNull('scope_rewrite_id')
            ->where('scope_type', ScopeTypeEnum::Product->value)->where('provider', SourceProviderEnum::Native->value)->get()->keyBy('id');

        return $lessons->filter(static function (AgentLesson $lesson) use ($items, $revisions, $proposals, $sources): bool {
            $item = $items->get($lesson->item_id);
            $revision = $revisions->get($lesson->native_revision_id);
            $proposal = $proposals->get($lesson->proposal_id);
            $source = $sources->get($lesson->source_id);

            return $proposal !== null && $lesson->isPublishedBy($proposal)
                && $revision !== null && $revision->item_id === $lesson->item_id
                && $source !== null && $source->organisation_id === $lesson->organisation_id && $source->product_id === $lesson->product_id
                && $item !== null && $item->source_id === $lesson->source_id && $item->product_id === $lesson->product_id
                && $item->stable_key === $lesson->id && $item->path === AgentLessonService::path($lesson->id)
                && $item->getRawOriginal('content_hash') === ($revision->metadata['item']['content_hash'] ?? null)
                && (int) $item->getRawOriginal('revision_generation') === (int) $revision->getRawOriginal('revision_generation');
        });
    }

    /**
     * Recheck the live gates for the index in a batch after reading candidates in the pinned vault.
     *
     * @param  list<AgentLesson>  $selected
     * @return array<string, true>
     */
    public function eligibleIndexIds(array $selected, PerimeterData $perimeter): array
    {
        if ($selected === [] || ! $this->lessons->isEnabled($selected[0]->organisation_id, $perimeter->scopeId, AgentLessonService::RECALL_ENABLED)) {
            return [];
        }
        $byId = collect($selected)->keyBy('id');
        $live = AgentLesson::query()->useWritePdo()->whereKey($byId->keys()->all())
            ->whereNull('suspended_at')->where('expires_at', '>', now('UTC'))->whereNotNull('evidence')->get()
            ->filter(static function (AgentLesson $lesson) use ($byId): bool {
                $previous = $byId->get($lesson->id);

                return $previous !== null && $lesson->native_revision_id === $previous->native_revision_id
                    && $lesson->approval_fingerprint === $previous->approval_fingerprint;
            });
        $endings = DB::table('agent_lesson_endings')->useWritePdo()->whereIn('lesson_id', $live->pluck('id')->all())->get()->keyBy('lesson_id');
        $live = $live->reject(function (AgentLesson $lesson) use ($endings, $perimeter): bool {
            $ending = $endings->get($lesson->id);

            return $ending !== null && $this->lessons->endsFor($ending, $perimeter);
        });
        $live = $this->lessons->withLiveApprovals($live, $endings->pluck('reference_item_id', 'lesson_id')->all());
        $live = $this->withCurrentPublishedRevisions($live, $perimeter);
        $live = $this->lessons->withReadableEvidence($perimeter, $this->lessons->readable($perimeter, $live));

        return $this->lessons->safeRecallIds(array_values($live->all()));
    }

    /**
     * Resolve an exact section after the historical read closes, using the same live gate as recall.
     *
     * @return array{section: array<string, mixed>, lesson: AgentLesson, perimeter: PerimeterData}|null
     */
    public function exact(Item $item, string $anchor, PerimeterData $perimeter, ?ApiKey $key): ?array
    {
        if ($anchor !== AgentLessonService::ANCHOR || $key === null || $perimeter->credentialId !== $key->id
            || $item->product_id === null || $key->organisation_id !== $item->organisation_id
            || ! $this->scopes->coversProduct($key->scope_type, $key->scope_id, $item->product_id)) {
            return null;
        }
        // The item names the product, so a broader credential needs no product_id to open a citation.
        $perimeter = $this->scopes->withinProduct($perimeter, $item->product_id);
        if ($perimeter === null) {
            return null;
        }

        $citation = $item->citation($anchor);
        $lesson = $this->lessons->forRevision($item->organisation_id, $item->source_id, $item->stable_key, $citation['revision_id'] ?? null);
        $boundActivity = $key->metadata['lesson_activity_type'] ?? null;
        if ($lesson === null || $lesson->item_id !== $item->id || ($boundActivity !== null && $boundActivity !== $lesson->activity_type)
            || ! $this->isStillEligible($lesson, $perimeter)) {
            return null;
        }

        $quote = '> '.$lesson->takeaway;

        return ['lesson' => $lesson, 'perimeter' => $perimeter, 'section' => [
            'id' => $item->id,
            'anchor' => $anchor,
            'trust' => TrustLevelEnum::Untrusted->value,
            'authority' => 'evidence',
            'status' => ItemStatusEnum::Active->value,
            'superseded_by' => null,
            'body' => $quote,
            'markdown' => $quote,
            'section_hash' => null,
            'content_hash' => null,
            'citation' => $citation,
        ]];
    }

    /** Dispatcher footers contain examples that are independent of the current task. */
    public static function taskText(#[\SensitiveParameter] string $task): string
    {
        return preg_split('/^\h*(?:\#{1,6}\h*)?(?:Instituta dogfooding|Lessons in daily work)\b/im', $task, 2)[0] ?? $task;
    }

    /** What a pack of this budget keeps free for lessons. */
    public static function maximumTokens(int $budget): int
    {
        return min(self::MAX_TOKENS, intdiv($budget, self::BUDGET_DIVISOR));
    }

    /**
     * Strip Italian articles and prepositions only when attached by elision.
     *
     * @return list<string>
     */
    public static function matchingTerms(#[\SensitiveParameter] string $text): array
    {
        $content = preg_replace("/(?<![\p{L}\p{N}])(?:all|dall|dell|nell|sull|coll|quell|quest|un|d|l)['’](?=\p{L}{2})/iu", '', $text);

        return SearchQueryData::terms($content ?? $text, additionalStopWords: self::ADDITIONAL_STOP_WORDS);
    }

    /**
     * Keep capitalised acronyms even when the lower-case spelling is a function word.
     *
     * @return list<string>
     */
    private static function stems(#[\SensitiveParameter] string $text): array
    {
        preg_match_all('/(?<![\p{L}\p{N}])\p{Lu}{2,}(?![\p{L}\p{N}])/u', $text, $acronyms);
        $words = [...self::matchingTerms($text), ...array_map(mb_strtolower(...), $acronyms[0])];

        return array_values(array_unique(array_map(self::stem(...), $words)));
    }

    /**
     * @param  list<string>  $ignored
     * @param  list<string>  $generic
     * @return list<string>
     */
    private static function focusTerms(#[\SensitiveParameter] string $focus, array $ignored, array $generic): array
    {
        $normalized = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $focus) ?? $focus));
        if (isset(self::RELAXED_FOCUS_PHRASES[$normalized])) {
            return array_map(self::stem(...), self::RELAXED_FOCUS_PHRASES[$normalized]);
        }

        $focusWords = array_diff(self::stems($focus), $ignored);

        return array_values(array_diff($focusWords, $generic));
    }

    private static function stem(string $word): string
    {
        $stem = SearchQueryData::wordPrefix($word);
        if ($stem === 'failure') {
            return 'fail';
        }
        if (preg_match('/\A[a-z]{3,}ing\z/', $stem) === 1) {
            $stem = substr($stem, 0, -3);
        }
        if ($stem !== $word) {
            // "running" and "dropped" double the last letter of the verb.
            $stem = (string) preg_replace('/(?<=[a-z]{2})([bdgmnprt])\1\z/', '$1', $stem);
        }

        return preg_match('/\A[a-z]{3,}e\z/', $stem) === 1 ? substr($stem, 0, -1) : $stem;
    }

    /**
     * The lessons that this reader could still receive. Those covered by a rule they can read must not use up
     * the limit, so a page that holds a covered lesson is read again without them.
     *
     * @return Collection<int, AgentLesson>
     */
    private function candidatesFor(PerimeterData $perimeter, string $organisationId, string $productId, ?string $activity, VaultVersion $vault, ?string $session): Collection
    {
        $candidates = $this->candidates($organisationId, $productId, $activity, $vault, $session);
        if ($candidates->every(static fn (AgentLesson $lesson): bool => $lesson->getAttribute('covering_rule_id') === null)) {
            return $candidates;
        }

        $ruleIds = Item::query()->useWritePdo()->where('status', ItemStatusEnum::Active->value)
            ->whereIn('id', DB::table('agent_lesson_endings')->join('agent_lessons', 'agent_lessons.id', '=', 'agent_lesson_endings.lesson_id')
                ->where('agent_lessons.organisation_id', $organisationId)->where('agent_lessons.product_id', $productId)
                ->where('agent_lesson_endings.ending', AgentLessonEndingEnum::PromotedToRule->value)->whereNull('agent_lesson_endings.improvement')
                ->select('agent_lesson_endings.reference_item_id'))->pluck('id');
        $readable = Item::query()->withinPerimeter($perimeter)->whereIn('items.id', $ruleIds)->pluck('items.id');

        return $this->candidates($organisationId, $productId, $activity, $vault, $session, array_values($ruleIds->diff($readable)->all()));
    }

    /**
     * @param  list<string>|null  $hiddenRuleIds  Rules this reader cannot read. Null: keep every lesson that a sync closed.
     * @return Collection<int, AgentLesson>
     */
    private function candidates(string $organisationId, string $productId, ?string $activity, VaultVersion $vault, ?string $session, ?array $hiddenRuleIds = null, ?string $otherActivity = null): Collection
    {
        // shortcut: bound the pilot scan to 200 scoped rows. Index reviewed triggers before expanding the pilot.
        $candidates = AgentLesson::query()->useWritePdo()
            ->join('proposals', 'proposals.id', '=', 'agent_lessons.proposal_id')
            ->join('sources', 'sources.id', '=', 'agent_lessons.source_id')
            ->join('item_revisions', 'item_revisions.id', '=', 'agent_lessons.native_revision_id')
            ->where('agent_lessons.organisation_id', $organisationId)->where('agent_lessons.product_id', $productId)
            ->where('sources.organisation_id', $organisationId)->where('sources.product_id', $productId)
            ->where('sources.scope_type', ScopeTypeEnum::Product->value)->where('sources.provider', SourceProviderEnum::Native->value)
            ->whereNull('sources.scope_rewrite_id')
            ->where('proposals.organisation_id', $organisationId)->where('proposals.product_id', $productId)
            ->whereColumn('proposals.source_id', 'agent_lessons.source_id')
            ->where('proposals.status', ProposalStatusEnum::Accepted->value)
            ->where('proposals.materialisation_status', ProposalMaterialisationStatusEnum::Applied->value)
            ->where('proposals.publication_method', 'reviewed')
            ->whereColumn('proposals.item_revision_id', 'agent_lessons.native_revision_id')
            ->whereColumn('item_revisions.item_id', 'agent_lessons.item_id')
            ->whereColumn('item_revisions.source_id', 'agent_lessons.source_id')
            ->where('item_revisions.organisation_id', $organisationId)->where('item_revisions.product_id', $productId)
            ->where('item_revisions.binding_generation', 0)->whereNull('item_revisions.withdrawn_at')
            ->whereIn('item_revisions.id', DB::table('vault_version_items')->where('vault_version_id', $vault->id)->select('item_revision_id'))
            ->when($session !== null, fn ($query) => $query->whereNotIn(
                'agent_lessons.id',
                DB::table('agent_lesson_deliveries')->where('agent_session_id', $session)->select('lesson_id'),
            ))
            ->whereNotNull('agent_lessons.approval_fingerprint')
            // A lesson that a synced rule closed stays a candidate for readers without that rule (AgentLessonService::endsFor).
            ->leftJoin('agent_lesson_endings', 'agent_lesson_endings.lesson_id', '=', 'agent_lessons.id')
            ->where(static fn ($endings) => $endings->whereNull('agent_lesson_endings.lesson_id')
                ->orWhere(static fn ($covered) => $covered->where('agent_lesson_endings.ending', AgentLessonEndingEnum::PromotedToRule->value)->whereNull('agent_lesson_endings.improvement')
                    ->when($hiddenRuleIds !== null, static fn ($hidden) => $hidden->whereIn('agent_lesson_endings.reference_item_id', $hiddenRuleIds ?? []))))
            ->whereNull('agent_lessons.suspended_at')->where('agent_lessons.expires_at', '>', now('UTC'))
            ->when($activity !== null, fn ($query) => $query->where('agent_lessons.activity_type', $activity))
            ->when($otherActivity !== null, fn ($query) => $query->where('agent_lessons.activity_type', '!=', $otherActivity))
            ->orderByDesc('proposals.decided_at')->orderByDesc('agent_lessons.id')->limit($otherActivity === null ? self::MAX_CANDIDATES + 1 : 1)
            ->get(['agent_lessons.*', 'item_revisions.revision_generation as reviewed_generation', 'proposals.stable_key as reviewed_key',
                'proposals.proposed_by_principal_id as submitter', 'agent_lesson_endings.reference_item_id as covering_rule_id']);

        if ($candidates->count() > self::MAX_CANDIDATES) {
            Log::notice('brain.lesson_recall_candidate_limit', ['product_id' => $productId, 'limit' => self::MAX_CANDIDATES]);
            $candidates->pop();
        }

        return $candidates;
    }

    /**
     * Suppress verbatim guidance already delivered from an authoritative rule.
     *
     * @param  list<string>  $statements
     */
    private function isCoveredByRule(string $takeaway, array $statements): bool
    {
        foreach ($statements as $statement) {
            if (mb_stripos($statement, $takeaway) !== false) {
                return true;
            }
        }

        return false;
    }
}
